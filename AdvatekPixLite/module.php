<?php

declare(strict_types=1);

/**
 * Advatek PixLite Mk3 – Pixel-LED-Controller (Monitoring + Identify)
 *
 * Standalone Device Module (Type 3). Kommunikation über die offene Mk3-API:
 *
 *   - HTTP GET  http://<host>/ver         → Version/Modell/Nickname (Auth-Flag)
 *   - WebSocket ws://<host>/<apiVer>       → Daten- und Steuerkanal
 *       Request : {"req":"<typ>","id":<n>,"params":{…}}
 *       Response: {"resp":"<typ>","id":<n>,"result":{"<typ-key>":{…}}}
 *
 * Read-Typen : constantRead, configRead, statisticRead, statusRead
 * Kommandos  : identify {duration:121|0}, modeLive, statisticReset, statisticSub
 *
 * Getestet gegen: PixLite E4-S Mk3, Firmware 3.11.1, API v1.7 (2026-07-05).
 * Identify-Kommando am Gerät live verifiziert.
 *
 * WICHTIG: Nicht jedes Modell hat Strom-/Sicherungs-/Spannungsmessung.
 * Die E4-S meldet pwrOut=false / pwrBanksIn=0 → PortCurrent/PortFuse/BankVoltage
 * werden nur bei entsprechend ausgestatteten Modellen (Power-Injection) angelegt.
 *
 * @author  FACE GmbH
 * @version 1.0
 * @see     API-FINDINGS.md
 */
class AdvatekPixLiteMk3 extends IPSModule
{
    // ─── Verbindung ─────────────────────────────────────────────────
    private const HTTP_TIMEOUT   = 4;   // Sekunden (für /ver)
    private const WS_TIMEOUT     = 5;   // Sekunden (gesamte WS-Transaktion)
    private const WS_DEFAULT_VER = 'v1.7';
    private const WS_USER        = 'admin';

    // ─── WebSocket-Nachrichtentypen ─────────────────────────────────
    private const REQ_CONSTANT   = 'constantRead';
    private const REQ_STATISTIC  = 'statisticRead';
    private const REQ_STATUS     = 'statusRead';
    private const REQ_IDENTIFY   = 'identify';
    private const REQ_MODE_LIVE  = 'modeLive';
    private const REQ_STAT_RESET = 'statisticReset';

    // Identify-Werte (aus Web-UI übernommen, live verifiziert)
    private const IDENTIFY_START = 121;
    private const IDENTIFY_STOP  = 0;

    // ─── Modul-Statuscodes ──────────────────────────────────────────
    private const STATUS_OK       = 102;
    private const STATUS_NO_HOST  = 200;
    private const STATUS_OFFLINE  = 201;

    // ═══════════════════════════════════════════════════════════════
    //  LIFECYCLE
    // ═══════════════════════════════════════════════════════════════

    public function Create()
    {
        parent::Create();

        // ── Properties ──────────────────────────────────────────
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Password', '');       // nur bei authReqd-Geräten
        $this->RegisterPropertyInteger('PollInterval', 30);  // Sekunden; 0 = aus

        // ── Attribute (Gerätefähigkeiten aus constantRead) ──────
        $this->RegisterAttributeInteger('PixPorts', 0);
        $this->RegisterAttributeBoolean('HasPwrOut', false);
        $this->RegisterAttributeBoolean('HasPwrBanks', false);
        $this->RegisterAttributeString('ApiPath', self::WS_DEFAULT_VER);

        // ── Timer ───────────────────────────────────────────────
        $this->RegisterTimer('PollTimer', 0, 'ADVPX_Poll($_IPS["TARGET"]);');

        // ── Profile ─────────────────────────────────────────────
        $this->EnsureProfiles();

        // ── Statusvariablen (immer vorhanden) ───────────────────
        $this->RegisterVariableString('Nickname', 'Nickname', '', 10);
        $this->RegisterVariableString('ProductName', 'Modell', '', 20);
        $this->RegisterVariableString('FirmwareVersion', 'Firmware', '', 30);
        $this->RegisterVariableString('APIVersion', 'API-Version', '', 40);

        $this->RegisterVariableBoolean('Online', 'Online', $this->GetProfileName('Online'), 50);
        $this->RegisterVariableString('Mode', 'Betriebsmodus', '', 60);

        $this->RegisterVariableBoolean('Identify', 'Identify', '~Switch', 70);
        $this->EnableAction('Identify');

        $this->RegisterVariableFloat('Temperature', 'Temperatur', '~Temperature', 80);
        $this->RegisterVariableFloat('TemperatureMin', 'Temperatur Min', '~Temperature', 90);
        $this->RegisterVariableFloat('TemperatureMax', 'Temperatur Max', '~Temperature', 100);

        $this->RegisterVariableInteger('PixOutFrameRate', 'Pixel Ausgabe-Framerate', $this->GetProfileName('Framerate'), 110);
        $this->RegisterVariableInteger('PixInFrameRate', 'Pixel Eingangs-Framerate', $this->GetProfileName('Framerate'), 120);

        $this->RegisterVariableBoolean('EthLinkUp', 'Ethernet-Link', $this->GetProfileName('Link'), 130);
        $this->RegisterVariableInteger('EthLinkSpeed', 'Ethernet-Geschwindigkeit', $this->GetProfileName('LinkSpeed'), 140);

        $this->RegisterVariableInteger('DiagErrorCount', 'Diagnose-Fehleranzahl', '', 150);
        $this->RegisterVariableString('DiagError', 'Diagnose-Meldung', '', 160);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $host = trim($this->ReadPropertyString('Host'));

        if ($host === '') {
            $this->SetStatus(self::STATUS_NO_HOST);
            $this->SetTimerInterval('PollTimer', 0);
            return;
        }

        $interval = $this->ReadPropertyInteger('PollInterval');
        $this->SetTimerInterval('PollTimer', $interval > 0 ? $interval * 1000 : 0);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->RequestInfo();
            $this->Poll();
        }
    }

    public function Destroy()
    {
        $prefix = 'ADVPX.' . $this->InstanceID . '.';
        foreach (IPS_GetVariableProfileList() as $p) {
            if (strpos($p, $prefix) === 0) {
                @IPS_DeleteVariableProfile($p);
            }
        }
        parent::Destroy();
    }

    // ═══════════════════════════════════════════════════════════════
    //  PUBLIC API (Prefix-Funktionen)
    // ═══════════════════════════════════════════════════════════════

    /**
     * Statistik + Status abrufen und alle Laufzeitvariablen aktualisieren.
     * Ermittelt zuerst die Erreichbarkeit über den leichten HTTP-/ver-Endpunkt.
     */
    public function Poll(): bool
    {
        // 1) Leichter Erreichbarkeits-/Versions-Check über HTTP.
        $ver = $this->HttpGetVer();
        if ($ver === false) {
            $this->SetOffline();
            return false;
        }
        $this->ParseVer($ver);

        // 2) Fähigkeiten sicherstellen (falls seit letztem ApplyChanges verloren).
        if ($this->ReadAttributeInteger('PixPorts') === 0) {
            $this->RequestInfo();
        }

        // 3) Laufzeitdaten über WebSocket holen.
        $resp = $this->WsExchange([
            ['req' => self::REQ_STATISTIC],
            ['req' => self::REQ_STATUS],
        ]);
        if ($resp === false) {
            // /ver ging, WS nicht → trotzdem online, aber Kommunikationsfehler loggen.
            $this->SetValueIfChanged('Online', true);
            $this->SetStatus(self::STATUS_OFFLINE);
            return false;
        }

        $this->SetValueIfChanged('Online', true);
        $this->SetStatus(self::STATUS_OK);

        if (isset($resp[self::REQ_STATISTIC]['statistic'])) {
            $this->ParseStatistic($resp[self::REQ_STATISTIC]['statistic']);
        }
        if (isset($resp[self::REQ_STATUS]['status'])) {
            $this->ParseStatus($resp[self::REQ_STATUS]['status']);
        }

        return true;
    }

    /**
     * Statische Geräteinfo (Version + Fähigkeiten) abrufen. Legt bzw. entfernt
     * modellabhängige Variablen (Ports/Strom/Sicherung/Spannung).
     */
    public function RequestInfo(): bool
    {
        $ver = $this->HttpGetVer();
        if ($ver !== false) {
            $this->ParseVer($ver);
        }

        $resp = $this->WsExchange([['req' => self::REQ_CONSTANT]]);
        if ($resp === false || !isset($resp[self::REQ_CONSTANT]['constant']['dev'])) {
            return false;
        }

        $dev = $resp[self::REQ_CONSTANT]['constant']['dev'];
        $pixPorts    = (int)($dev['pixPorts'] ?? 0);
        $hasPwrOut   = (bool)($dev['pwrOut'] ?? false);
        $hasPwrBanks = (int)($dev['pwrBanksIn'] ?? 0) > 0;

        $this->WriteAttributeInteger('PixPorts', $pixPorts);
        $this->WriteAttributeBoolean('HasPwrOut', $hasPwrOut);
        $this->WriteAttributeBoolean('HasPwrBanks', $hasPwrBanks);

        $this->MaintainCapabilityVariables($pixPorts, $hasPwrOut, $hasPwrBanks);
        return true;
    }

    /**
     * Front-LED-Identify starten (blinkt orange).
     * @param int $Duration Dauer in Sekunden (Standard 121 = UI-Startwert).
     */
    public function Identify(int $Duration = self::IDENTIFY_START): bool
    {
        if ($Duration <= 0) {
            return $this->StopIdentify();
        }
        $resp = $this->WsExchange([['req' => self::REQ_IDENTIFY, 'params' => ['duration' => $Duration]]]);
        $ok = $resp !== false;
        if ($ok) {
            $this->SetValueIfChanged('Identify', true);
        }
        return $ok;
    }

    /**
     * Identify stoppen.
     */
    public function StopIdentify(): bool
    {
        $resp = $this->WsExchange([['req' => self::REQ_IDENTIFY, 'params' => ['duration' => self::IDENTIFY_STOP]]]);
        $ok = $resp !== false;
        if ($ok) {
            $this->SetValueIfChanged('Identify', false);
        }
        return $ok;
    }

    /**
     * Roh-Request an die WS-API senden (Debug/Test-Center).
     * @param string $Request z. B. "statisticRead", "statusRead", "configRead"
     */
    public function SendRawRequest(string $Request): string
    {
        $Request = trim($Request);
        if ($Request === '') {
            return 'ERROR: leerer Request';
        }
        $resp = $this->WsExchange([['req' => $Request]]);
        if ($resp === false) {
            return 'ERROR: keine Antwort';
        }
        return json_encode($resp, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // ═══════════════════════════════════════════════════════════════
    //  REQUEST ACTION (UI)
    // ═══════════════════════════════════════════════════════════════

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Identify':
                if ((bool)$Value) {
                    $this->Identify(self::IDENTIFY_START);
                } else {
                    $this->StopIdentify();
                }
                break;

            default:
                $this->SendDebug(__FUNCTION__, 'Unbekannter Ident: ' . $Ident, 0);
        }
    }

    // ═══════════════════════════════════════════════════════════════
    //  PRIVATE: Parsing
    // ═══════════════════════════════════════════════════════════════

    private function ParseVer($data): void
    {
        if (!is_array($data)) {
            return;
        }
        $result = $data['result'] ?? $data;

        $nickname = (string)($result['nickname'] ?? '');
        $prodName = (string)($result['prodName'] ?? '');
        $fwVer    = (string)($result['fwVer'] ?? '');

        $this->SetValueIfChanged('Nickname', $nickname);
        $this->SetValueIfChanged('ProductName', $prodName);
        $this->SetValueIfChanged('FirmwareVersion', $fwVer);

        // apiVer: [{"maj":"v1","min":[0,7]}] → Gerät nennt sich selbst "v1.7"
        // (maj + letzte min-Zahl); dieser String ist zugleich der WS-Pfad.
        $apiStr = '';
        if (isset($result['apiVer'][0])) {
            $a = $result['apiVer'][0];
            $maj = (string)($a['maj'] ?? '');
            if (is_array($a['min'] ?? null) && count($a['min']) > 0) {
                $apiStr = $maj . '.' . (int)end($a['min']);
            } else {
                $apiStr = trim($maj . '.' . (string)($a['min'] ?? ''), '.');
            }
            if ($apiStr !== '') {
                $this->WriteAttributeString('ApiPath', $apiStr);
            }
        }
        $this->SetValueIfChanged('APIVersion', $apiStr);

        // Instanz-Zusammenfassung im Objektbaum.
        if ($nickname !== '' || $prodName !== '') {
            $summary = trim($nickname . ' – ' . $prodName, ' –');
            if ($fwVer !== '') {
                $summary .= ' (FW ' . $fwVer . ')';
            }
            $this->SetSummary($summary);
        }
    }

    private function ParseStatistic(array $stat): void
    {
        // Temperatur
        if (isset($stat['dev']['temp'])) {
            $t = $stat['dev']['temp'];
            if (isset($t['current'])) {
                $this->SetValueIfChanged('Temperature', (float)$t['current']);
            }
            if (isset($t['min'])) {
                $this->SetValueIfChanged('TemperatureMin', (float)$t['min']);
            }
            if (isset($t['max'])) {
                $this->SetValueIfChanged('TemperatureMax', (float)$t['max']);
            }
        }

        // Frameraten
        if (isset($stat['pixData']['outFrmRate'])) {
            $this->SetValueIfChanged('PixOutFrameRate', (int)$stat['pixData']['outFrmRate']);
        }
        if (isset($stat['pixData']['inFrmRate'])) {
            $this->SetValueIfChanged('PixInFrameRate', (int)$stat['pixData']['inFrmRate']);
        }

        // Ethernet-Link (externe Ports; erstes Element)
        if (isset($stat['eth']['extp']['linkUp'][0])) {
            $this->SetValueIfChanged('EthLinkUp', (bool)$stat['eth']['extp']['linkUp'][0]);
        }
        if (isset($stat['eth']['extp']['linkSpeed'][0])) {
            $this->SetValueIfChanged('EthLinkSpeed', (int)$stat['eth']['extp']['linkSpeed'][0]);
        }

        // Diagnose
        if (isset($stat['diag']['errCnt'])) {
            $this->SetValueIfChanged('DiagErrorCount', (int)$stat['diag']['errCnt']);
        }
        if (isset($stat['diag']['err'])) {
            $this->SetValueIfChanged('DiagError', (string)$stat['diag']['err']);
        }

        // Bank-Spannung (nur bei Power-Injection-Modellen; mV → V)
        if ($this->ReadAttributeBoolean('HasPwrBanks')
            && isset($stat['dev']['bankVolt'][0]) && is_numeric($stat['dev']['bankVolt'][0])) {
            $this->SetValueIfChanged('BankVoltage', ((float)$stat['dev']['bankVolt'][0]) / 1000.0);
        }

        // Port-Strom / Sicherung (nur bei pwrOut-Modellen).
        // Struktur von pixPwrOuts konnte auf der E4-S (pwrOut=false, Wert null)
        // nicht verifiziert werden → defensiv parsen. Siehe API-FINDINGS.md.
        if ($this->ReadAttributeBoolean('HasPwrOut') && is_array($stat['pixPwrOuts'] ?? null)) {
            foreach ($stat['pixPwrOuts'] as $i => $port) {
                if (!is_array($port)) {
                    continue;
                }
                $n = $i + 1;
                if (isset($port['current']) && @$this->GetIDForIdent('PortCurrent' . $n)) {
                    $this->SetValueIfChanged('PortCurrent' . $n, (int)$port['current']);
                }
                $fuse = $port['fuseGood'] ?? ($port['fuse'] ?? null);
                if ($fuse !== null && @$this->GetIDForIdent('PortFuse' . $n)) {
                    $this->SetValueIfChanged('PortFuse' . $n, (bool)$fuse);
                }
            }
        }
    }

    private function ParseStatus(array $status): void
    {
        if (isset($status['mode'])) {
            $this->SetValueIfChanged('Mode', (string)$status['mode']);
        }
        if (isset($status['identify'])) {
            $this->SetValueIfChanged('Identify', (int)$status['identify'] > 0);
        }
    }

    private function SetOffline(): void
    {
        $this->SetValueIfChanged('Online', false);
        if ($this->GetStatus() != self::STATUS_OFFLINE) {
            $this->LogMessage('Advatek ' . $this->ReadPropertyString('Host') . ' nicht erreichbar', KL_WARNING);
        }
        $this->SetStatus(self::STATUS_OFFLINE);
    }

    // ═══════════════════════════════════════════════════════════════
    //  PRIVATE: HTTP (/ver)
    // ═══════════════════════════════════════════════════════════════

    /**
     * GET /ver – liefert das dekodierte JSON oder false.
     * @return array|false
     */
    private function HttpGetVer()
    {
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '') {
            return false;
        }
        $url = 'http://' . $host . '/ver';

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::HTTP_TIMEOUT);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::HTTP_TIMEOUT);
        $response = curl_exec($ch);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($response === false || $response === '') {
            $this->SendDebug('HTTP /ver', 'Fehler: ' . $error, 0);
            return false;
        }
        $data = json_decode((string)$response, true);
        if (!is_array($data)) {
            $this->SendDebug('HTTP /ver', 'Ungültiges JSON: ' . substr((string)$response, 0, 200), 0);
            return false;
        }
        return $data;
    }

    // ═══════════════════════════════════════════════════════════════
    //  PRIVATE: WebSocket-Client (RFC 6455, reines PHP)
    // ═══════════════════════════════════════════════════════════════

    /**
     * Öffnet eine kurzlebige WebSocket-Verbindung, sendet alle Requests und
     * sammelt die zugehörigen Responses ein.
     *
     * @param array $requests Liste von ['req' => string, 'params' => array?]
     * @return array|false    Map resp-Typ → result-Objekt, oder false bei Fehler
     */
    private function WsExchange(array $requests)
    {
        $host = trim($this->ReadPropertyString('Host'));
        if ($host === '' || count($requests) === 0) {
            return false;
        }
        $path = '/' . ltrim($this->ReadAttributeString('ApiPath'), '/');

        // Optionale Authentifizierung (nur bei authReqd-Geräten).
        $password = $this->ReadPropertyString('Password');
        if ($password !== '') {
            // Annahme: encodedPassword = md5(password). Auf einem Gerät ohne
            // Passwort nicht verifizierbar – siehe API-FINDINGS.md.
            $path .= '?user=' . rawurlencode(self::WS_USER) . '&auth=' . md5($password);
        }

        $expected = [];
        foreach ($requests as $r) {
            $expected[$r['req']] = true;
        }

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(
            'tcp://' . $host . ':80',
            $errno,
            $errstr,
            self::WS_TIMEOUT
        );
        if ($fp === false) {
            $this->SendDebug('WS', 'Verbindung fehlgeschlagen: ' . $errstr . ' (' . $errno . ')', 0);
            return false;
        }
        stream_set_timeout($fp, self::WS_TIMEOUT);
        $deadline = microtime(true) + self::WS_TIMEOUT;

        // ── Handshake ───────────────────────────────────────────
        $key = base64_encode(random_bytes(16));
        $handshake = "GET {$path} HTTP/1.1\r\n"
            . "Host: {$host}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n";
        fwrite($fp, $handshake);

        $headers = $this->WsReadHandshake($fp, $deadline);
        if ($headers === false || strpos($headers, ' 101 ') === false) {
            $this->SendDebug('WS', 'Handshake fehlgeschlagen: ' . substr((string)$headers, 0, 120), 0);
            fclose($fp);
            return false;
        }

        // ── Requests senden ─────────────────────────────────────
        $id = 1;
        foreach ($requests as $r) {
            $msg = ['req' => $r['req'], 'id' => $id++];
            if (isset($r['params'])) {
                $msg['params'] = $r['params'];
            }
            $payload = json_encode($msg, JSON_UNESCAPED_SLASHES);
            $this->SendDebug('WS TX', $payload, 0);
            fwrite($fp, $this->WsEncodeFrame($payload));
        }

        // ── Responses einsammeln ────────────────────────────────
        $collected = [];
        while (count($collected) < count($expected) && microtime(true) < $deadline) {
            $frame = $this->WsReadFrame($fp, $deadline);
            if ($frame === false) {
                break;
            }
            [$opcode, $data] = $frame;

            if ($opcode === 0x8) { // Close
                break;
            }
            if ($opcode === 0x9) { // Ping → Pong
                fwrite($fp, $this->WsEncodeFrame($data, 0xA));
                continue;
            }
            if ($opcode !== 0x1 && $opcode !== 0x2) { // nur Text/Binary
                continue;
            }

            $obj = json_decode($data, true);
            if (!is_array($obj) || !isset($obj['resp'])) {
                continue; // notify/Sonstiges ignorieren
            }
            $type = (string)$obj['resp'];
            if (isset($expected[$type]) && !isset($collected[$type])) {
                if (isset($obj['err'])) {
                    $this->SendDebug('WS RX', 'Fehler für ' . $type . ': ' . json_encode($obj['err']), 0);
                    $collected[$type] = []; // als beantwortet werten, aber leer
                } else {
                    $this->SendDebug('WS RX', $type . ' erhalten', 0);
                    $collected[$type] = $obj['result'] ?? [];
                }
            }
        }

        // ── Sauberer Close ──────────────────────────────────────
        @fwrite($fp, $this->WsEncodeFrame('', 0x8));
        @fclose($fp);

        if (count($collected) === 0) {
            return false;
        }
        return $collected;
    }

    /**
     * Liest die HTTP-Upgrade-Antwort bis zum Header-Ende (\r\n\r\n).
     * @return string|false
     */
    private function WsReadHandshake($fp, float $deadline)
    {
        $buf = '';
        while (strpos($buf, "\r\n\r\n") === false && microtime(true) < $deadline) {
            $chunk = fread($fp, 512);
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($fp);
                if (!empty($meta['timed_out'])) {
                    return false;
                }
                usleep(10000);
                continue;
            }
            $buf .= $chunk;
            if (strlen($buf) > 8192) {
                break;
            }
        }
        return $buf === '' ? false : $buf;
    }

    /**
     * Kodiert einen maskierten Client-Frame (RFC 6455).
     */
    private function WsEncodeFrame(string $payload, int $opcode = 0x1): string
    {
        $b1 = 0x80 | ($opcode & 0x0F); // FIN + opcode
        $len = strlen($payload);
        $header = chr($b1);

        if ($len <= 125) {
            $header .= chr(0x80 | $len);
        } elseif ($len <= 0xFFFF) {
            $header .= chr(0x80 | 126) . pack('n', $len);
        } else {
            $header .= chr(0x80 | 127) . pack('J', $len);
        }

        $mask = random_bytes(4);
        $header .= $mask;

        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }
        return $header . $masked;
    }

    /**
     * Liest genau einen (nicht maskierten) Server-Frame.
     * @return array{0:int,1:string}|false  [opcode, payload]
     */
    private function WsReadFrame($fp, float $deadline)
    {
        $h = $this->WsReadExact($fp, 2, $deadline);
        if ($h === false) {
            return false;
        }
        $b1 = ord($h[0]);
        $b2 = ord($h[1]);
        $opcode = $b1 & 0x0F;
        $masked = ($b2 & 0x80) !== 0;
        $len = $b2 & 0x7F;

        if ($len === 126) {
            $ext = $this->WsReadExact($fp, 2, $deadline);
            if ($ext === false) {
                return false;
            }
            $len = unpack('n', $ext)[1];
        } elseif ($len === 127) {
            $ext = $this->WsReadExact($fp, 8, $deadline);
            if ($ext === false) {
                return false;
            }
            $len = unpack('J', $ext)[1];
        }

        $maskKey = '';
        if ($masked) {
            $maskKey = $this->WsReadExact($fp, 4, $deadline);
            if ($maskKey === false) {
                return false;
            }
        }

        $payload = $len > 0 ? $this->WsReadExact($fp, $len, $deadline) : '';
        if ($payload === false) {
            return false;
        }

        if ($masked && $len > 0) {
            for ($i = 0; $i < $len; $i++) {
                $payload[$i] = $payload[$i] ^ $maskKey[$i % 4];
            }
        }
        return [$opcode, $payload];
    }

    /**
     * Liest exakt $count Bytes oder bricht bei Timeout/Deadline ab.
     * @return string|false
     */
    private function WsReadExact($fp, int $count, float $deadline)
    {
        $buf = '';
        while (strlen($buf) < $count && microtime(true) < $deadline) {
            $chunk = fread($fp, $count - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($fp);
                if (!empty($meta['timed_out']) || feof($fp)) {
                    return false;
                }
                usleep(5000);
                continue;
            }
            $buf .= $chunk;
        }
        return strlen($buf) === $count ? $buf : false;
    }

    // ═══════════════════════════════════════════════════════════════
    //  PRIVATE: Variablen & Profile
    // ═══════════════════════════════════════════════════════════════

    /**
     * Legt modellabhängige Variablen an bzw. entfernt sie (MaintainVariable).
     */
    private function MaintainCapabilityVariables(int $pixPorts, bool $hasPwrOut, bool $hasPwrBanks): void
    {
        // Bank-Spannung
        $this->MaintainVariable('BankVoltage', 'Versorgungsspannung', VARIABLETYPE_FLOAT, '~Volt', 200, $hasPwrBanks);

        // Pro-Port Strom + Sicherung (nur bei Power-Injection-Modellen)
        $maxPorts = 32; // großzügige Obergrenze für Cleanup
        for ($n = 1; $n <= $maxPorts; $n++) {
            $keep = $hasPwrOut && $n <= $pixPorts;
            $this->MaintainVariable('PortCurrent' . $n, 'Strom Port ' . $n, VARIABLETYPE_INTEGER, $this->GetProfileName('mA'), 300 + $n, $keep);
            $this->MaintainVariable('PortFuse' . $n, 'Sicherung Port ' . $n, VARIABLETYPE_BOOLEAN, $this->GetProfileName('Fuse'), 400 + $n, $keep);
        }
    }

    private function SetValueIfChanged(string $ident, $value): void
    {
        $vid = @$this->GetIDForIdent($ident);
        if (!$vid) {
            return;
        }
        $old = GetValue($vid);
        if (is_float($old) || is_float($value)) {
            if (round((float)$old, 3) === round((float)$value, 3)) {
                return;
            }
        } elseif ($old === $value) {
            return;
        }
        $this->SetValue($ident, $value);
    }

    private function GetProfileName(string $suffix): string
    {
        return 'ADVPX.' . $this->InstanceID . '.' . $suffix;
    }

    private function EnsureProfiles(): void
    {
        $pOnline = $this->GetProfileName('Online');
        if (!IPS_VariableProfileExists($pOnline)) {
            IPS_CreateVariableProfile($pOnline, VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileAssociation($pOnline, false, 'Offline', 'Close', 0xFF0000);
            IPS_SetVariableProfileAssociation($pOnline, true, 'Online', 'Ok', 0x00CC00);
            IPS_SetVariableProfileIcon($pOnline, 'Network');
        }

        $pLink = $this->GetProfileName('Link');
        if (!IPS_VariableProfileExists($pLink)) {
            IPS_CreateVariableProfile($pLink, VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileAssociation($pLink, false, 'Kein Link', 'Close', 0xFF0000);
            IPS_SetVariableProfileAssociation($pLink, true, 'Link aktiv', 'Ok', 0x00CC00);
        }

        $pLinkSpeed = $this->GetProfileName('LinkSpeed');
        if (!IPS_VariableProfileExists($pLinkSpeed)) {
            IPS_CreateVariableProfile($pLinkSpeed, VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText($pLinkSpeed, '', ' Mbit/s');
            IPS_SetVariableProfileIcon($pLinkSpeed, 'Network');
        }

        $pFrame = $this->GetProfileName('Framerate');
        if (!IPS_VariableProfileExists($pFrame)) {
            IPS_CreateVariableProfile($pFrame, VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText($pFrame, '', ' fps');
            IPS_SetVariableProfileIcon($pFrame, 'Graph');
        }

        $pMa = $this->GetProfileName('mA');
        if (!IPS_VariableProfileExists($pMa)) {
            IPS_CreateVariableProfile($pMa, VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileText($pMa, '', ' mA');
            IPS_SetVariableProfileIcon($pMa, 'Electricity');
        }

        $pFuse = $this->GetProfileName('Fuse');
        if (!IPS_VariableProfileExists($pFuse)) {
            IPS_CreateVariableProfile($pFuse, VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileAssociation($pFuse, false, 'Defekt', 'Warning', 0xFF0000);
            IPS_SetVariableProfileAssociation($pFuse, true, 'OK', 'Ok', 0x00CC00);
        }
    }
}
