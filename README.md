# SymconDeye

IP-Symcon-Bibliothek für **Deye-Mikrowechselrichter** (SUN-M-Reihe, z. B.
MI 2000W, auch baugleiche Bosswerk-Geräte) mit WLAN-Loggerstick. Sie liest
den Wechselrichter lokal aus, ohne Cloud.

> 🙏 **Thanks to [Krzysztof Białek](https://github.com/kbialek) for
> [deye-inverter-mqtt](https://github.com/kbialek/deye-inverter-mqtt) and to
> [Jonathan McCrohan](https://github.com/jmccrohan) for
> [pysolarmanv5](https://github.com/jmccrohan/pysolarmanv5).** Their register
> map and protocol documentation made this library possible. The code here is
> written independently.

Die Bibliothek enthält zwei Module:

| Modul | Art | Aufgabe |
|---|---|---|
| **Solarman V5 Gateway** | Splitter | verpackt Modbus-Anfragen im Solarman-V5-Rahmen des Sticks |
| **Deye Mikrowechselrichter** | Gerät | liest die Register und schreibt die Variablen |

Das Gateway spricht nach oben dieselbe Schnittstelle wie das ModBus Gateway
von IP-Symcon. Ist der Wechselrichter per RS485 angebunden, hängt das
Gerätemodul deshalb ebenso unter einem normalen ModBus Gateway.

## Voraussetzungen

- IP-Symcon ab 9.1 (bis Modulversion 1.1: ab 8.0)
- Deye-Mikrowechselrichter mit Loggerstick im lokalen Netz, Port 8899
- die Seriennummer des Sticks (Aufkleber am Stick, **nicht** die des
  Wechselrichters)

## Einrichtung

1. In der **Modulsteuerung** (Kern-Instanzen → Modules) diese URL hinzufügen:
   `https://github.com/HeikoSchroers/SymconDeye`
2. Eine Instanz **Deye Mikrowechselrichter** anlegen. Symcon legt dazu ein
   **Solarman V5 Gateway** und einen **Client Socket** an.
3. In der Instanz **Deye Mikrowechselrichter** eintragen:
   - Adresse des Sticks
   - Port **8899** und Unit-ID **1** (Vorgabe)
   - Seriennummer des Sticks
   - Abfrageintervall (Vorgabe 10 Sekunden)
4. **Änderungen übernehmen**. Die Instanz trägt Seriennummer und Unit-ID ins
   Gateway und Adresse und Port in den Client Socket ein.

Hängt der Wechselrichter per RS485 an einem ModBus Gateway, bleibt die
Seriennummer leer. Den Modus des ModBus Gateways (meist RTU over TCP) stellt
die Instanz dann nicht ein; er bleibt im Gateway.

Gateway und Client Socket werden **nicht** von Hand eingestellt. Die Instanz
trägt ihre Werte selbst ein, und zwar nur, wenn sie abweichen. Ohne
Abweichung werden Gateway und Socket nicht neu angewendet; die Verbindung
bleibt dann bestehen. Im Gateway sind die Felder gesperrt, die von der
Instanz kommen. Den Socket sperrt Symcon nicht. Was dort von Hand geändert
wird, überschreibt die Instanz beim nächsten Speichern.

**Verbindung testen** (unten im Formular) prüft Gateway und Socket und liest
einmal alle Werte. Darüber steht, wann zuletzt erfolgreich gelesen wurde.

### Nachts ruht die Verbindung (ab Version 1.3)

Ohne PV-Spannung ist der Stick aus. Die Instanz geht dann so vor:

1. Fällt die Verbindung aus, baut sie den Client Socket einmal neu auf. Das
   genügt tagsüber, wenn der Stick nur die Verbindung getrennt hat.
2. Klappt das nicht, prüft sie jede Minute, ob der Port des Sticks antwortet.
   Den Socket fasst sie dabei nicht an.
3. Antwortet der Port drei Minuten lang nicht, schaltet sie den Client Socket
   aus (er zeigt dann den Status „inaktiv“). Im Protokoll steht einmal
   „Der Stick antwortet nicht (nachts ist er aus). Die Verbindung ruht, bis
   er wieder da ist.“
4. Antwortet der Port wieder, schaltet sie den Socket ein. Im Protokoll
   steht einmal „Der Stick antwortet wieder. Verbindung eingeschaltet.“

Der Haken „Verbindung aktiv“ der Instanz bleibt dabei gesetzt. Ein
ausgeschalteter Client Socket ist nachts also der Normalfall und kein
Fehler. „Verbindung testen“ sagt in diesem Zustand, dass die Verbindung ruht.

Bis Version 1.2 baute die Instanz den Socket nachts jede Minute neu auf.
Das gab zwei Protokollzeilen je Minute und dazu die Fehlermeldungen der
Verbindungsversuche von IP-Symcon.

### Umstieg auf Version 1.3

Nichts zu tun. Nach dem Update schaltet die Instanz den Client Socket aus,
solange der Stick nicht antwortet (s. „Nachts ruht die Verbindung“).

### Umstieg auf Version 1.2

Ab 1.2 bauen beide Module auf `IPSModuleStrict` auf und brauchen IP-Symcon
9.1. Instanzen, Variablen und Archiv bleiben, wie sie sind. Zu beachten:

- Die Variablen des Moduls sind von außen schreibgeschützt. Ein Skript, das
  sie mit `SetValue()` beschreibt, scheitert.
- Legt ein Skript die Instanz mit `IPS_CreateInstance()` an, entsteht das
  Gateway nicht mehr von selbst. Die Konsole legt Gateway und Client Socket
  wie bisher an.
- Binärdaten laufen zwischen Client Socket, Gateway und Gerät HEX-kodiert.
  Wer ein eigenes Modul unter das Solarman V5 Gateway hängt, schickt das
  Feld `Data` mit `bin2hex()` und bekommt die Antwort HEX-kodiert zurück.

### Umstieg von Version 1.0

Bis 1.0 standen Adresse und Port im Client Socket, Seriennummer und
Geräte-ID im Gateway. Nach dem Update übernimmt jede bestehende Instanz diese
Werte einmalig in ihre eigenen Felder. Instanzen werden dabei nicht neu angelegt,
Variablen und Archiv bleiben. Gateway und Socket werden nur angewendet, wenn
ein Wert abweicht.

## Variablen

| Bereich | Variablen |
|---|---|
| Status | Verbindung, letzte Aktualisierung |
| Wechselrichter | AC-Wirkleistung, DC-Leistung gesamt, Netzspannung, Netzstrom, Netzfrequenz, Kühlkörpertemperatur |
| Ertrag | heute, gesamt |
| je Eingang 1–4 | Spannung, Strom, Leistung, Ertrag heute, Ertrag gesamt |

Die Leistung je Eingang ist Spannung × Strom; das Gerät meldet sie nicht
selbst. Die DC-Leistung ist die Summe der Eingänge.

Leistung, Spannung, Strom und Frequenz nutzen die Vorlagen von IP-Symcon.
Leistungen ab 1000 W erscheinen deshalb in kW, unter 1 W in mW. Der Wert in
der Variable bleibt in Watt. Die Icons stehen in der Darstellung und lassen
sich am Objekt überschreiben.

Die Gesamtzähler werden nie auf 0 gesetzt. Eine 0 ist immer ein Lesefehler,
und das Archiv würde den ganzen Stand sonst neu zählen.

**Nachts** ist der Stick ohne PV-Spannung aus. Bei einem Lesefehler setzt
das Modul zunächst nur „Verbindung" auf getrennt; die Werte bleiben stehen,
damit kurze Aussetzer keine Nullen ins Archiv schreiben. Kommt länger keine
Antwort (Vorgabe 300 Sekunden), zeigen Leistung und Strom 0. Den Client
Socket schaltet die Instanz so lange aus (s. „Nachts ruht die Verbindung“).

Das Modul liest nur. Es schreibt nichts an den Wechselrichter.

## Eigenheiten des Sticks

- Der Stick schickt jede Antwort an **alle** verbundenen Clients, auch die
  Antworten auf fremde Anfragen. Das Gateway nimmt deshalb nur Antworten an,
  deren Folgenummer, Geräte-ID, Funktion, Länge und CRC zur eigenen Anfrage
  passen.
- Er verträgt nur wenige gleichzeitige Verbindungen. Neben einer anderen
  Software, die ebenfalls abfragt, kann es zu Aussetzern kommen.
- Manche Sticks hängen an die Modbus-Antwort eine zweite CRC an. Das
  Gateway wertet nur die erste aus.
- 32-Bit-Werte stehen mit dem niedrigen Wort zuerst.

## Quellen

- Register: [kbialek/deye-inverter-mqtt](https://github.com/kbialek/deye-inverter-mqtt),
  `docs/metric_group_micro.md` (Apache-2.0). Übernommen sind nur Adressen
  und Faktoren; jedes verwendete Register ist am Gerät geprüft.
- Protokoll: [Beschreibung des Solarman-V5-Protokolls](https://pysolarmanv5.readthedocs.io/en/stable/solarmanv5_protocol.html)
  aus pysolarmanv5. Der Code hier ist eigenständig geschrieben.

## Lizenz

MIT, siehe [LICENSE](LICENSE).
