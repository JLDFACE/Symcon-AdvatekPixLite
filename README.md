# Symcon-AdvatekPixLite

IP-Symcon-Modul zur **Überwachung** (und Identify-Steuerung) eines
**Advatek PixLite Mk3** Pixel-LED-Controllers über dessen offene HTTP/WS-API.

Getestet gegen **PixLite E4-S Mk3**, Firmware 3.11.1, API v1.7.

## Funktionen

- Erreichbarkeit (Online-Status) via HTTP-`/ver`-Endpunkt
- Modell, Firmware, API-Version, Nickname
- Temperatur (aktuell / Min / Max)
- Pixel-Frameraten (Ein-/Ausgang)
- Ethernet-Link-Status und -Geschwindigkeit
- Diagnose-Fehlerzähler und -meldung
- Betriebsmodus (live / SHOWTime …)
- **Identify** (Front-LED blinken) als schaltbare Variable + Buttons
- Modellabhängig (nur bei Power-Injection-Controllern): Versorgungsspannung,
  Strom und Sicherungsstatus pro Port

## Installation

1. Modul-Store → eigene Module → dieses Repository hinzufügen
   (`https://github.com/JLDFACE/Symcon-AdvatekPixLite`).
2. Instanz „Advatek PixLite Mk3" anlegen.
3. **IP-Adresse** des Controllers eintragen. Passwort nur, falls am Gerät
   eine Anmeldung aktiviert wurde (Standard: keine).
4. Abfrageintervall wählen (Standard 30 s, 0 = Polling aus).

## Konfiguration

| Eigenschaft | Bedeutung |
|---|---|
| IP-Adresse / Hostname | Adresse des Controllers im LAN |
| Admin-Passwort | nur bei Geräten mit aktivierter Auth (siehe Hinweis unten) |
| Abfrageintervall | Poll-Takt in Sekunden, 0 schaltet das Polling ab |

## Öffentliche Funktionen

```php
ADVPX_Poll(int $InstanzID): bool;                 // Statistik + Status abrufen
ADVPX_RequestInfo(int $InstanzID): bool;          // Version + Fähigkeiten abrufen
ADVPX_Identify(int $InstanzID, int $Duration);    // Identify starten (Sekunden)
ADVPX_StopIdentify(int $InstanzID): bool;         // Identify stoppen
ADVPX_SendRawRequest(int $InstanzID, string $Req);// Roh-WS-Request (Debug)
```

## Alarmierung

Das Modul liefert die Rohdaten; die Alarmlogik gehört in Symcon-Ereignisse.
Sinnvolle Trigger:

- `Online` → false (Controller weg)
- `Temperature` > Schwellwert
- `DiagErrorCount` > 0
- `EthLinkUp` → false
- (Power-Modelle) `PortFuseX` → false, `BankVoltage` außerhalb Toleranz

## Technischer Hinweis

Die Mk3-API nutzt einen **WebSocket** (`ws://<host>/v1.7`) als Datenkanal;
nur `/ver` ist ein reiner HTTP-Endpunkt. Das Modul öffnet pro Abfrage eine
kurzlebige WS-Verbindung (RFC-6455-Client in reinem PHP), sendet die Reads,
sammelt die Antworten ein und schließt wieder — kein persistenter Socket.

**Passwortgeschützte Geräte:** Auf dem Testgerät war keine Auth aktiv
(`authReqd:false`). Die Web-UI hängt bei gesetztem Passwort
`?user=admin&auth=<encodedPassword>` an die WS-URL; die Kodierung ist
mutmaßlich `md5(passwort)` (im JS via `md5`-Routine), **jedoch ungetestet**.
Für Geräte mit Passwort daher als experimentell betrachten.

Details der API-Erkundung: siehe [API-FINDINGS.md](API-FINDINGS.md).
