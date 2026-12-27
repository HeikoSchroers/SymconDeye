<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/VerbindungKette.php';
require_once __DIR__ . '/../libs/Darstellung.php';

/**
 * Deye-Mikrowechselrichter (SUN-M-Reihe, z. B. MI 2000W) mit vier Eingaengen.
 *
 * Die Instanz haengt unter dem Solarman V5 Gateway dieser Bibliothek (WLAN-
 * Stick, Port 8899) oder unter einem ModBus Gateway von IP-Symcon, falls der
 * Wechselrichter per RS485 angebunden ist. Adresse, Port, Unit-ID und die
 * Seriennummer des Sticks stehen in dieser Instanz; sie traegt sie selbst in
 * Gateway und Socket ein (libs/VerbindungKette.php).
 *
 * Registertabelle: kbialek/deye-inverter-mqtt, docs/metric_group_micro.md
 * (Apache-2.0; uebernommen sind nur Adressen und Faktoren, kein Code).
 * Jedes verwendete Register ist am Geraet geprueft.
 *
 * Eigenheiten des Geraets:
 * 1. 32-Bit-Werte: niedriges Wort zuerst.
 * 2. Je Eingang gibt es Spannung und Strom, aber keine Leistung. Die
 *    Leistung je Eingang ist deshalb U x I.
 * 3. Nachts ohne PV-Spannung ist der Stick aus. Dann bleiben die letzten
 *    Werte stehen; nach einer Weile ohne Antwort setzt das Modul die
 *    Leistungen auf 0 (die Abendleistung waere sonst die ganze Nacht da).
 *    Den Client Socket schaltet es so lange aus und prueft nur noch, ob der
 *    Stick wieder antwortet (pflegeVerbindung()).
 */
class DeyeMikrowechselrichter extends IPSModuleStrict
{
    // TestConnection() ist unten ueberschrieben und ruft die Fassung der Kette auf.
    use \SymconDeye\VerbindungKette {
        TestConnection as private testeKette;
    }
    use \SymconDeye\Darstellung;

    // Modus eines ModBus Gateways nicht anfassen: per RS485 ist es oft RTU.
    private const VERBINDUNG = ['Port' => 8899, 'GatewayMode' => null, 'LoggerSerial' => true];
    private const SOLARMAN_GATEWAY = '{CAA0055F-135C-4BCB-A952-D42190C25CEC}';
    private const MODBUS_GATEWAY = '{A5F663AB-C400-4FE5-B207-4D67CC030564}';
    private const MODBUS_TX = '{E310B701-4AE7-458E-B618-EC13A1A6F6A8}';

    private const BLOECKE = [[40, 40], [80, 40]];

    /** Sekunden zwischen zwei Pruefungen, ob der Stick wieder antwortet. */
    private const PROBE_ALLE = 60;
    /** Antwortet der Stick so viele Sekunden nicht, wird der Client Socket ausgeschaltet. */
    private const RUHE_NACH = 180;

    /** Register je Eingang: Spannung, Strom, Ertrag heute, Ertrag gesamt (lo, hi). */
    private const EINGAENGE = [
        1 => [109, 110, 65, 69],
        2 => [111, 112, 66, 71],
        3 => [113, 114, 67, 74],
        4 => [115, 116, 68, 77],
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyInteger('Interval', 10);
        $this->RegisterPropertyInteger('ZeroAfter', 300);
        $this->RegisterTimer('Update', 0, 'DEYE_Update($_IPS[\'TARGET\']);');
        $this->registriereVerbindung();
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->registerVariables();
        $this->SetTimerInterval('Update', max(2, $this->ReadPropertyInteger('Interval')) * 1000);
        $this->wendeVerbindungAn();
    }

    public function GetConfigurationForm(): string
    {
        return $this->formularMitVerbindung(__DIR__ . '/form.json');
    }

    /**
     * Die Konsole legt beim Anlegen ein eigenes Gateway an (frueher
     * RequireParent): das Solarman V5 Gateway fuer den WLAN-Stick oder ein
     * ModBus Gateway fuer RS485. Ein Gateway je Geraet, weil das Geraet seine
     * Unit-ID und die Seriennummer des Sticks dort selbst eintraegt
     * (libs/VerbindungKette.php).
     */
    public function GetCompatibleParents(): string
    {
        return (string) json_encode(['type' => 'require', 'moduleIDs' => [self::SOLARMAN_GATEWAY, self::MODBUS_GATEWAY]]);
    }

    // ===================== Oeffentliche Funktionen =====================

    /** Liest alle Register und schreibt die Variablen. */
    public function Update(): bool
    {
        $r = [];
        foreach (self::BLOECKE as [$start, $anzahl]) {
            $teil = $this->readRegisters($start, $anzahl);
            if ($teil === null || count($teil) < $anzahl) {
                $this->leseFehler(sprintf('Block %d..%d nicht lesbar', $start, $start + $anzahl - 1));
                return false;
            }
            $r += $teil;
        }

        $this->SetValue('AC_P', self::u32($r, 86) * 0.1);
        $this->SetValue('AC_U', $r[73] * 0.1);
        $this->SetValue('AC_I', $r[76] * 0.1);
        $this->SetValue('AC_F', $r[79] * 0.01);
        $this->SetValue('TEMP', $r[90] * 0.01);
        $this->SetValue('E_HEUTE', $r[60] * 0.1);

        // Zaehlerstaende nie auf 0 setzen: eine 0 ist immer ein Lesefehler,
        // und das Archiv zaehlt sonst den ganzen Stand neu.
        $gesamt = self::u32($r, 63) * 0.1;
        if ($gesamt > 0) {
            $this->SetValue('E_GESAMT', $gesamt);
        }

        $dc = 0.0;
        foreach (self::EINGAENGE as $n => [$u, $i, $heute, $ges]) {
            $spannung = $r[$u] * 0.1;
            $strom = $r[$i] * 0.1;
            $p = $spannung * $strom;   // Eigenheit 2
            $dc += $p;
            $this->SetValue("PV{$n}_U", $spannung);
            $this->SetValue("PV{$n}_I", $strom);
            $this->SetValue("PV{$n}_P", round($p, 1));
            $this->SetValue("PV{$n}_E_HEUTE", $r[$heute] * 0.1);
            $g = self::u32($r, $ges) * 0.1;
            if ($g > 0) {
                $this->SetValue("PV{$n}_E_GESAMT", $g);
            }
        }
        $this->SetValue('DC_P', round($dc, 1));

        $this->SetValue('STAND', time());
        $this->SetValue('STATUS', true);
        return true;
    }

    /**
     * "Verbindung testen". Ruht die Verbindung (pflegeVerbindung()), ist der
     * Client Socket ausgeschaltet. Die Pruefung der Kette hielte das fuer den
     * abgewaehlten Haken "Verbindung aktiv". Deshalb zuerst nachsehen, ob der
     * Stick wieder antwortet, und den Socket dann einschalten.
     */
    public function TestConnection(): bool
    {
        [, $so] = $this->kette();
        $host = trim($this->ReadPropertyString('Host'));
        if ($so > 0 && $host !== '' && $this->ReadPropertyBoolean('Open') && !IPS_GetProperty($so, 'Open')) {
            $port = $this->ReadPropertyInteger('Port');
            if (!self::antwortet($host, $port)) {
                echo sprintf(
                    'Der Stick antwortet nicht auf %s:%d. Die Verbindung ruht, bis er wieder da ist; das Modul prüft das jede Minute. %s',
                    $host,
                    $port,
                    $this->hinweisOhneAntwort()
                );
                return false;
            }
            if ($this->schalteSocket($so, true)) {
                $this->SetBuffer('WegSeit', '');
                $this->LogMessage('Der Stick antwortet wieder. Verbindung eingeschaltet.', KL_MESSAGE);
            }
        }
        return $this->testeKette();
    }

    /** Fuer "Verbindung testen" (libs/VerbindungKette.php). */
    private function hinweisOhneAntwort(): string
    {
        return 'Nachts ohne PV-Spannung ist der Stick aus. Tagsüber Adresse und Seriennummer des Sticks prüfen.';
    }

    // ===================== Lesen =====================

    /**
     * Lesefehler: zuerst nur den Status setzen. Kurze Aussetzer sollen keine
     * Nullen ins Archiv schreiben (Eigenheit 3).
     */
    private function leseFehler(string $text): void
    {
        $this->SendDebug('Update', $text, 0);
        $this->SetValue('STATUS', false);

        $nach = $this->ReadPropertyInteger('ZeroAfter');
        if ($nach <= 0 || time() - (int) $this->GetValue('STAND') < $nach) {
            return;
        }
        // Spannung, Temperatur und Ertrag bleiben stehen; sie stimmen auch nachts.
        $idents = ['AC_P', 'DC_P', 'AC_I'];
        foreach (array_keys(self::EINGAENGE) as $n) {
            $idents[] = "PV{$n}_P";
            $idents[] = "PV{$n}_I";
        }
        foreach ($idents as $ident) {
            if ($this->GetValue($ident) != 0) {
                $this->SetValue($ident, 0.0);
            }
        }
    }

    /** Liest Holding-Register (Funktion 3). Gibt [Adresse => Wert] oder null. */
    private function readRegisters(int $start, int $anzahl): ?array
    {
        $daten = $this->sendModbus(3, $start, $anzahl);
        if ($daten === null) {
            return null;
        }
        $reg = [];
        for ($i = 0; $i + 1 < strlen($daten) && intdiv($i, 2) < $anzahl; $i += 2) {
            $reg[$start + intdiv($i, 2)] = (ord($daten[$i]) << 8) | ord($daten[$i + 1]);
        }
        return $reg;
    }

    /**
     * Eine Leseanfrage ans Gateway. Gibt die Registerdaten ohne Funktionscode
     * und Byteanzahl zurueck oder null bei Fehler.
     */
    private function sendModbus(int $funktion, int $adresse, int $anzahl): ?string
    {
        if (!$this->HasActiveParent()) {
            $this->pflegeVerbindung();
            return null;
        }
        $fehler = '';
        set_error_handler(static function (int $nr, string $text) use (&$fehler): bool {
            $fehler = $text;
            return true;
        });
        try {
            $antwort = $this->SendDataToParent(json_encode([
                'DataID'   => self::MODBUS_TX,
                'Function' => $funktion,
                'Address'  => $adresse,
                'Quantity' => $anzahl,
                'Data'     => '',
            ]));
        } catch (Throwable $e) {
            $fehler = $e->getMessage();
            $antwort = false;
        } finally {
            restore_error_handler();
        }
        // Das ModBus Gateway liefert die Antwort als rohe Bytes. Das Solarman
        // V5 Gateway liefert sie HEX-kodiert: Die Rueckgabe eines PHP-Moduls
        // behandelt IP-Symcon als Text, rohe Bytes kaemen nicht unversehrt an.
        // Verwechseln laesst sich das nicht - eine rohe Antwort beginnt mit
        // dem Funktionscode (3), eine HEX-Antwort mit der Ziffer "0".
        if (is_string($antwort) && !self::stimmig($antwort, $funktion)
            && strlen($antwort) % 2 === 0 && ctype_xdigit($antwort)) {
            $roh = (string) hex2bin($antwort);
            if (self::stimmig($roh, $funktion)) {
                $antwort = $roh;
            }
        }
        if (!is_string($antwort) || strlen($antwort) < 2) {
            $this->SendDebug('Modbus', sprintf('F%d %d/%d: %s', $funktion, $adresse, $anzahl, $fehler ?: 'keine Antwort'), 0);
            return null;
        }
        if (ord($antwort[0]) & 0x80) {
            $this->SendDebug('Modbus', sprintf('F%d %d/%d: Ausnahme %d', $funktion, $adresse, $anzahl, ord($antwort[1])), 0);
            return null;
        }
        // Funktionscode, Byteanzahl, dann die Daten.
        return substr($antwort, 2);
    }

    /** Passt die Laenge zur Antwort auf eine Leseanfrage (bzw. Ausnahme)? */
    private static function stimmig(string $a, int $funktion): bool
    {
        if (strlen($a) < 2) {
            return false;
        }
        if (ord($a[0]) === ($funktion | 0x80)) {
            return strlen($a) === 2;
        }
        return ord($a[0]) === $funktion && strlen($a) === 2 + ord($a[1]);
    }

    // ===================== Verbindung =====================

    /**
     * Haelt die Verbindung zum Stick, ohne nachts das Protokoll zu fuellen.
     * Steht hier an Stelle von weckeSocket() aus libs/VerbindungKette.php.
     *
     * Der Stick geht ohne PV-Spannung aus. Bis Version 1.2 wendete das Modul
     * den Client Socket dann jede Minute neu an. Das gab zwei Protokollzeilen
     * je Minute, dazu die Fehlermeldungen, mit denen IP-Symcon seine eigenen
     * Verbindungsversuche quittiert (27.12.2026: 534 + 534 + 19 Zeilen).
     *
     * Ablauf, hoechstens ein Schritt je PROBE_ALLE Sekunden:
     * 1. Faellt die Verbindung aus, wird der Socket einmal neu angewendet. Das
     *    genuegt tagsueber, wenn der Stick nur die Verbindung getrennt hat.
     * 2. Klappt das nicht, prueft das Modul nur noch, ob der Port des Sticks
     *    antwortet. Den Socket fasst es dabei nicht an.
     * 3. Antwortet der Port RUHE_NACH Sekunden lang nicht, schaltet es den
     *    Socket aus. Dann versucht auch IP-Symcon nichts mehr.
     * 4. Antwortet der Port wieder, schaltet es den Socket ein.
     *
     * Der Haken "Verbindung aktiv" des Geraets bleibt dabei, wie er ist. Wird
     * das Geraet neu angewendet, traegt gleicheKetteAb() den Socket wieder als
     * offen ein. Danach laeuft der Ablauf von vorn.
     */
    private function pflegeVerbindung(): void
    {
        [, $so] = $this->kette();
        $host = trim($this->ReadPropertyString('Host'));
        if ($so === 0 || !$this->ReadPropertyBoolean('Open') || $host === '') {
            return;
        }
        $ruht = !IPS_GetProperty($so, 'Open');
        if (!$ruht && IPS_GetInstance($so)['InstanceStatus'] < IS_EBASE) {
            return;   // Der Socket steht: Dann fehlt es am Gateway, nicht an der Verbindung.
        }
        if (time() - (int) $this->GetBuffer('Probe') < self::PROBE_ALLE) {
            return;
        }
        $this->SetBuffer('Probe', (string) time());

        $wegSeit = (int) $this->GetBuffer('WegSeit');
        if ($wegSeit !== 0 && (int) $this->GetValue('STAND') >= $wegSeit) {
            $wegSeit = 0;   // Seitdem wurde wieder gelesen: Das ist ein neuer Ausfall.
        }
        if ($wegSeit === 0) {
            if (!$ruht && $this->schalteSocket($so, true)) {
                $this->SetBuffer('WegSeit', '');
                return;   // Schritt 1 hat gereicht.
            }
            $this->SetBuffer('WegSeit', (string) time());
            return;
        }

        if (self::antwortet($host, $this->ReadPropertyInteger('Port'))) {
            if ($this->schalteSocket($so, true)) {
                $this->SetBuffer('WegSeit', '');
                if ($ruht) {
                    $this->LogMessage('Der Stick antwortet wieder. Verbindung eingeschaltet.', KL_MESSAGE);
                }
            }
            return;
        }
        if (!$ruht && time() - $wegSeit >= self::RUHE_NACH) {
            $this->schalteSocket($so, false);
            $this->LogMessage('Der Stick antwortet nicht (nachts ist er aus). Die Verbindung ruht, bis er wieder da ist.', KL_MESSAGE);
        }
    }

    /** Antwortet der Port? Verbindung aufbauen und gleich wieder schliessen, hoechstens 1 s. */
    private static function antwortet(string $host, int $port): bool
    {
        $nr = 0;
        $text = '';
        $verbindung = @fsockopen($host, $port, $nr, $text, 1.0);
        if ($verbindung === false) {
            return false;
        }
        fclose($verbindung);
        return true;
    }

    /**
     * Schaltet den Client Socket ein oder aus und wendet ihn an. Gibt zurueck,
     * ob er danach verbunden ist.
     */
    private function schalteSocket(int $so, bool $offen): bool
    {
        // Ein Socket, der sein Ziel nicht erreicht, meldet das beim Anwenden
        // als Warnung. Die soll den Abruf nicht abbrechen.
        $fehler = '';
        set_error_handler(static function (int $nr, string $text) use (&$fehler): bool {
            $fehler = $text;
            return true;
        });
        try {
            if ((bool) IPS_GetProperty($so, 'Open') !== $offen) {
                IPS_SetProperty($so, 'Open', $offen);
            }
            IPS_ApplyChanges($so);
        } catch (\Throwable $e) {
            $fehler = $e->getMessage();
        } finally {
            restore_error_handler();
        }
        $status = IPS_GetInstance($so)['InstanceStatus'];
        $this->SendDebug('Verbindung', sprintf(
            '#%d %s: %s',
            $so,
            $offen ? 'eingeschaltet' : 'ausgeschaltet',
            $status === IS_ACTIVE ? 'verbunden' : ($fehler ?: 'Status ' . $status)
        ), 0);
        return $status === IS_ACTIVE;
    }

    // ===================== Variablen =====================

    /** Die Helfer p...() und registriereVariable() stehen in libs/Darstellung.php. */
    private function registerVariables(): void
    {
        $pos = 0;
        $v = function (string $ident, string $name, int $typ, array $darstellung) use (&$pos): void {
            $pos += 10;
            $this->registriereVariable($ident, $name, $typ, $darstellung, $pos);
        };
        $bool = VARIABLETYPE_BOOLEAN;
        $int = VARIABLETYPE_INTEGER;
        $float = VARIABLETYPE_FLOAT;

        // Vorlagen von IP-Symcon. "Leistung" zeigt ab 1000 W in kW.
        $leistung = static fn (string $icon, int $stellen, float $max): array => self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_POWER,
            ['ICON' => $icon, 'DIGITS' => $stellen, 'MIN' => 0, 'MAX' => $max]
        );
        $spannung = static fn (float $max): array => self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_VOLTAGE,
            ['MIN' => 0, 'MAX' => $max]
        );
        $strom = static fn (float $max): array => self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_CURRENT,
            ['MIN' => 0, 'MAX' => $max]
        );

        $v('STATUS', 'Verbindung', $bool, self::pBool('getrennt', 'verbunden', 'network-wired'));
        $v('STAND', 'Letzte Aktualisierung', $int, self::pZeit());

        $v('AC_P', 'AC-Wirkleistung', $float, $leistung('plug-circle-bolt', 1, 2000));
        $v('DC_P', 'DC-Leistung gesamt', $float, $leistung('solar-panel', 1, 2000));
        $v('AC_U', 'Netzspannung', $float, $spannung(280));
        $v('AC_I', 'Netzstrom', $float, $strom(16));
        $v('AC_F', 'Netzfrequenz', $float, self::pVorlage(
            VARIABLE_TEMPLATE_VALUE_PRESENTATION_FREQUENCY,
            ['ICON' => 'wave-sine', 'MIN' => 45, 'MAX' => 55]
        ));
        $v('TEMP', 'Kühlkörpertemperatur', $float, self::pWert(' °C', 1, 'temperature-half', -20, 100));

        // Die Vorlage "Energie" rechnet in Wh; die Zaehler stehen in kWh.
        $v('E_HEUTE', 'Ertrag heute', $float, self::pWert(' kWh', 2, 'solar-panel', 0, 20));
        $v('E_GESAMT', 'Ertrag gesamt', $float, self::pWert(' kWh', 1, 'meter-bolt'));

        foreach (array_keys(self::EINGAENGE) as $n) {
            $v("PV{$n}_U", "Eingang $n Spannung", $float, $spannung(60));
            $v("PV{$n}_I", "Eingang $n Strom", $float, $strom(20));
            $v("PV{$n}_P", "Eingang $n Leistung", $float, $leistung('solar-panel', 0, 600));
            $v("PV{$n}_E_HEUTE", "Eingang $n Ertrag heute", $float, self::pWert(' kWh', 2, 'solar-panel', 0, 10));
            $v("PV{$n}_E_GESAMT", "Eingang $n Ertrag gesamt", $float, self::pWert(' kWh', 1, 'meter-bolt'));
        }
    }

    /** 32 Bit, niedriges Wort zuerst (Eigenheit 1). */
    private static function u32(array $r, int $lo): int
    {
        return ($r[$lo] ?? 0) | (($r[$lo + 1] ?? 0) << 16);
    }
}
