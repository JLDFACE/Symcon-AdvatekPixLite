# CLAUDE.md — Advatek PixLite Mk3 IP-Symcon-Modul

## Projektübersicht

IP-Symcon-Modul (PHP) zur **Überwachung + Identify** eines Advatek PixLite Mk3
Pixel-LED-Controllers über dessen offene HTTP/WS-API.

- **Architektur:** Standalone Device (Type 3), kein Parent-IO
- **Protokoll:** HTTP `GET /ver` (Version/Erreichbarkeit) + WebSocket
  `ws://<host>/v1.7` (Daten & Steuerung)
- **WS-Client:** RFC-6455 in reinem PHP (Raw-Socket, kurzlebig pro Poll)
- **Prefix:** `ADVPX`
- **Getestet gegen:** PixLite E4-S Mk3, FW 3.11.1, API v1.7 (2026-07-05,
  IP 192.168.2.117 „Keller Server")

## API — verifiziert am Gerät (2026-07-05)

Vollständige Erkundung in **API-FINDINGS.md**. Kernpunkte:

- **Request:** `{"req":"<typ>","id":<n>,"params":{…}}`
- **Response:** `{"resp":"<typ>","id":<n>,"result":{"<key>":{…}}}`
- **Reads:** `constantRead` (Fähigkeiten), `statisticRead`, `statusRead`, `configRead`
- **Kommandos:** `identify {duration:121|0}` ✅ live verifiziert, `modeLive`,
  `statisticReset`, `statisticSub` (Push-Abo, noch ungenutzt)
- **Auth:** Testgerät `authReqd:false`. Bei Passwort:
  `?user=admin&auth=<md5(pw)?>` — Kodierung angenommen, **ungetestet**.

### Modellabhängigkeit (WICHTIG)

`constant.dev` liefert Fähigkeiten. Die E4-S hat **keine** Leistungsmessung
(`pwrOut:false`, `pwrBanksIn:0`) → `statistic.pixPwrOuts:null`,
`dev.bankVolt:[]`. Deshalb werden `PortCurrentN` / `PortFuseN` / `BankVoltage`
**nur bei entsprechenden Modellen** via `MaintainVariable()` angelegt. Die
genaue Struktur von `pixPwrOuts` konnte mangels Power-Modell **nicht**
verifiziert werden → defensiv geparst (`current`, `fuseGood`/`fuse`), bei
echtem Power-Modell prüfen!

## FACE-Konventionen (eingehalten)

- Timer-Callback in Prefix-Form: `ADVPX_Poll($_IPS["TARGET"])`
- `KR_READY`-Guard in `ApplyChanges()`
- Eigener Online-Status via `SetStatus()` (102/200/201), kein `HasActiveParent`
- `SetValueIfChanged()` statt blindem `SetValue()`
- Instanz-Profile `ADVPX.<InstanceID>.<Suffix>`, Cleanup in `Destroy()`
- Kein `UpdateFormField`
- HTTP/WS mit harten Timeouts; Poll-Fehler reißen den Timer nie ab
- Passwort nie ins Debug-Log

## Dateistruktur

```
Symcon-AdvatekPixLite/
├── library.json               ← Library {554ED2FE-…}
├── README.md
├── CLAUDE.md                   ← diese Datei
├── API-FINDINGS.md            ← API-Erkundung + Rohdaten-Referenz
├── captures/                  ← rohe JSON-Responses vom echten Gerät
└── AdvatekPixLite/
    ├── module.json            ← Type 3, Prefix ADVPX, {0513DE43-…}
    ├── module.php             ← Hauptklasse inkl. WS-Client
    └── form.json
```

## Getestet / verifiziert

- PHP-WS-Client (Handshake, Frame-Encode/Decode, Parsing) gegen echtes Gerät ✅
- `constantRead`/`statisticRead`/`statusRead` geparst ✅
- `identify` start/stop über PHP-WS-Client ✅
- `php -l` fehlerfrei, alle JSON-Dateien valide ✅

## Weiterer Ausbau (Ideen)

1. `statisticSub` — Push statt Polling (persistenter WS über Symcon-Timer/Buffer)
2. SHOWTime-Steuerung (Szenen/Playlists, Intensität, statische Farbe) —
   req-Wrapping am Gerät noch rekonstruieren (Modus muss SHOWTime sein)
3. Configurator-Modul via UDP-Discovery (Advatek Assistant Broadcast)
4. Passwort-Auth an einem Gerät mit aktivierter Anmeldung verifizieren
5. `pixPwrOuts`-Struktur an einem Power-Injection-Modell (E16-S o. ä.) prüfen
```
