# Advatek PixLite Mk3 — API-Findings

Erhoben am **2026-07-05** gegen echtes Gerät im LAN.

- **Modell:** PixLite E4-S Mk3 · **Nickname:** "Keller Server"
- **IP:** 192.168.2.117 · **MAC:** E0:B6:F5:E0:AB:4D
- **Firmware:** 3.11.1 · **API-Version:** v1.7 · **SPA-Version:** 7a392de6
- **Web-UI:** HTTP/1.0, `Server: PixLite`, Single-Page-App (JS inline im gzip-HTML, keine externen Bundles). **Kein HTTPS** auf diesem Gerät.
- **Auth:** `authReqd: false` → **keine Anmeldung nötig** (auf diesem Gerät). Web-UI würde sonst `?user=<u>&auth=<encodedPassword>` an die WS-URL hängen.

## Architektur der API

Zwei Kanäle:

1. **HTTP GET `/ver`** — einziger relevanter reiner HTTP-Endpunkt. Liefert Geräte-/Versions-Kurzinfo inkl. `authReqd`. Ideal als Erreichbarkeits-/Discovery-Check.
   Die Pfade `/dashboard`, `/statistics`, `/system`, `/scenes` … sind **nur SPA-Router-Routen**, keine API-Endpunkte.
2. **WebSocket** — der eigentliche Daten- und Steuerkanal.
   - URL: `ws://<host>/v1.7`  (Pfad = API-Version; `wss://` bei HTTPS)
   - Mit Auth: `ws://<host>/v1.7?user=<user>&auth=<encodedPassword>`
   - **Request:** `{"req":"<typ>","id":<n>,"params":{…}}` (params optional)
   - **Response:** `{"resp":"<typ>","id":<n>,"result":{"<typ-key>":{…}}}` bzw. bei Fehler `{"resp":"<typ>","id":<n>,"err":{"msg":"…"}}`
   - **Notify:** unaufgeforderte Pushes kommen als `{"notify":"<typ>",…}` (z. B. `configChange`).

## HTTP-Endpunkte

| Endpunkt | Methode | Auth | Response (Beispiel) | Zweck |
|---|---|---|---|---|
| `/ver` | GET | nein | siehe unten | Version, Modell, Nickname, `authReqd` |

`/ver`-Response:
```json
{"resp":"version","result":{"apiVer":[{"maj":"v1","min":[0,7]}],
"fwVer":"3.11.1","prodName":"PixLite E4-S Mk3","prodFamily":1349089331,
"prodFamilyName":"PixLite Mk3","nickname":"Keller Server","oem":0,
"fwCheckBit":0,"authReqd":false,
"operUser":{"en":true,"authReqd":false},"spaVer":"7a392de6"}}
```

## WebSocket-Nachrichtentypen

### Lesen (Request → Response)

| req | result-Key | Inhalt | Datei |
|---|---|---|---|
| `constantRead` | `constant` | Statische Gerätefähigkeiten (unveränderlich): `ver`, `dev`, `pixTypes` | captures/constantRead.json |
| `configRead` | `config` | Konfiguration (Netz, Ports, Protokolle …) | captures/configRead.json |
| `statisticRead` | `statistic` | Laufzeitdaten: Temperatur, Netz, Frameraten, Ethernet/Art-Net-Zähler, Diagnose | captures/statisticRead.json |
| `statusRead` | `status` | Betriebsmodus, Identify-Status, Output-Intensitäten | captures/statusRead.json |

Beim App-Start werden alle vier per `{req:type,id:n}` gesendet (Funktion `rP()`).

### Kommandos (Write / Aktion)

| req | params | Wirkung | Verifiziert |
|---|---|---|---|
| `identify` | `{"duration":121}` | Front-LED-Identify **starten** (121 = START-Wert der UI) | ✅ **live verifiziert** 2026-07-05 |
| `identify` | `{"duration":0}` | Identify **stoppen** | ✅ **live verifiziert** 2026-07-05 |

`identify`-Response spiegelt das komplette `status`-Objekt zurück mit
`result.status.identify` = gesetzter Duration (121) bzw. 0 nach Stop.
| `modeLive` | — | In Live-Data-Modus schalten | aus JS |
| `statisticReset` | — | Statistik-Min/Max/Zähler zurücksetzen | aus JS |
| `statisticSub` | — | **Statistik abonnieren** (Push statt Polling!) | aus JS |
| `fileList` / `fileUpldStart` / `fwUploadStart` | … | SD-Karte / Datei-/FW-Upload (binäre Folge-Frames) | aus JS, irrelevant fürs Monitoring |

SHOWTime-Wiedergabe (Szenen/Playlists) läuft über ein Status-Modell mit
`op:"modePlayback"`, `params.op` und `usrAction` (`playScene` / `playPlaylist`);
exaktes req-Wrapping noch nicht final rekonstruiert → **Ausbaustufe, später**.

## Gerätefähigkeiten dieses Modells (`constant.dev`) — WICHTIG fürs Modul

```json
{"prodName":"PixLite E4-S Mk3","prodCode":4,"pixPorts":4,"auxPorts":1,
 "pwrOut":false,"pwrBanksIn":0,"pwrPixVolts":false,
 "maxPixs":1020,"maxPixUnis":24,"ethPorts":1,
 "factIpAddr":"192.168.0.50","macAddr":"E0B6F5E0AB4D"}
```

**Konsequenz:** Die E4-S Mk3 hat **keine** Strom-/Sicherungs-/Bank-Spannungs-Messung
(`pwrOut=false`, `pwrBanksIn=0`). Deshalb liefert `statistic`:
- `dev.bankVolt: []` (leer)
- `pixPwrOuts: null`

→ Die im ursprünglichen Briefing geplanten Variablen **PortCurrent / PortFuse /
BankVoltage existieren auf diesem Gerät nicht**. Das Modul muss diese Variablen
**capability-abhängig** anlegen (aus `constant.dev.pwrOut` / `pwrBanksIn`),
sonst hätte man tote Variablen. Größere Modelle mit Power-Injection liefern sie.

## Tatsächlich überwachbare Werte (E4-S Mk3)

Aus `statisticRead.result.statistic`:

| Pfad | Beispiel | Bedeutung | Modul-Variable |
|---|---|---|---|
| `dev.temp.current` | 41 | Temperatur °C | `Temperature` (`~Temperature`) |
| `dev.temp.min` / `.max` | 38 / 42 | Min/Max °C | `TemperatureMin` / `TemperatureMax` |
| `net.ipAddr` | 192.168.2.117 | IP | (Info) |
| `pixData.outFrmRate` | 1 | Ausgabe-Framerate | `PixOutFrameRate` |
| `pixData.inFrmRate` | 0 | Eingangs-Framerate (Live-Data) | `PixInFrameRate` |
| `pixData.overrun` / `overrunDrop` | 893 / 48 | Overrun-Zähler / -Drops | Diagnose |
| `ethProt.artNet.inGoodOther` | … | Art-Net-Pakete gut | Diagnose |
| `ethProt.artNet.inUni.timedOut[]` | [true×7] | Universen-Timeout (keine Daten) | ggf. „Datenquelle aktiv?" |
| `eth.extp.linkUp[]` / `linkSpeed[]` | [true] / [100] | Ethernet-Link | `EthLinkUp` / `EthLinkSpeed` |
| `diag.errCnt` / `diag.err` | 0 / "" | Diagnose-Fehler | `DiagErrorCount` / `DiagError` |

Aus `statusRead.result.status`: `mode` ("live"/…), `identify` (0/121), `outInt[]` (Intensitäten).

## Test-Werkzeug

`/tmp/mk3ws.mjs` (Node ≥ 22, globales `WebSocket`): verbindet, sendet die
vier Read-Requests, speichert Responses nach `captures/`. Aufruf:
`node /tmp/mk3ws.mjs "ws://192.168.2.117/v1.7"`.

## Offene Punkte / To-Do vor Steuerung

- [ ] `identify`-Kommando real senden (sichtbarer Smoke-Test) und Response prüfen.
- [ ] `statisticSub`-Push-Verhalten testen (Intervall? eigenes Frame?).
- [ ] SHOWTime-req-Wrapping final rekonstruieren (nur falls Steuerung gewünscht).
- [ ] Verhalten bei gesetztem Passwort (`encodedPassword`-Ableitung im JS finden).
