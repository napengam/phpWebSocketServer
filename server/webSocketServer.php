<?php

require __DIR__ . '/RFC_6455.php';

class webSocketServer {

    use RFC_6455; // TRAIT to implement methods required by RFC6455

    public
            $logging = '',
            $Sockets = [],
            $bufferLength = 40960,
            $bufferChunk = 8192,
            $maxBufferSize = 5242880, // Maximum total buffer limit (5 MB) per client
            $maxHandshakeSize = 16384,
            $handshakeTimeout = 5,
            $maxWriteBuffer = 5242880,
            $errorReport = E_ALL,
            $timeLimit = 0,
            $implicitFlush = true,
            $Clients = [],
            $clientIPs = [],
            $maxPerIP = 0, // 0 = unlimited
            $allowedIP = [],
            $trustedProxies = ['127.0.0.1', '::1'],
            $allowedOrigins = [], // e.g., ['https://example.com']
            $phpClientSecret = 'abc123',
            $opcode = 1,
            $pingInterval = 0,
            $maxChunks = 100,
            $maxClients = 0,
            $fin;
    protected
            $isSSL = false,
            $token,
            $Address,
            $Port,
            $socketMaster,
            $allApps = [],
            $serverSecret,
            $writeBuffers = [],
            $running = true;

    function __construct($Address, $logger, $certFile = '', $pkFile = '') {

        $errno = 0;
        $errstr = '';
        $this->logging = $logger;
        $this->token = bin2hex(random_bytes(8));
        $this->serverSecret = random_bytes(32);

        $context = stream_context_create();
        $Port = '';
        $secure = $this->isSecure($Address, $Port);
        if ($Port === '') {
            $Port = '80';
        }
        $this->Address = $Address;
        $this->Port = $Port;

        if ($secure && !empty($certFile) && !empty($pkFile) && file_exists($certFile) && file_exists($pkFile)) {
            $develop = GetAllConfig::load()['develop']['developsystem'] ?? false;
            stream_context_set_option($context, 'ssl', 'local_cert', $certFile);
            stream_context_set_option($context, 'ssl', 'local_pk', $pkFile);
            stream_context_set_option($context, 'ssl', 'verify_peer', false);
            stream_context_set_option($context, 'ssl', 'verify_peer_name', false);
            stream_context_set_option($context, 'ssl', 'allow_self_signed', $develop);
            stream_context_set_option($context, 'ssl', 'crypto_method', STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
            $this->isSSL = true;
        } else {
            $this->isSSL = false;
        }

        $usingSSL = 'tcp://';
        $socket = @stream_socket_server("$usingSSL$Address:$Port", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

        if (!$socket) {
            $this->Log("Error $errno creating stream: $errstr");
            openlog('websock', LOG_PID, LOG_USER);
            syslog(LOG_ERR, "Error $errno creating stream: $errstr with $usingSSL$Address:$Port");
            closelog();
            exit(1);
        }

        $modeNotice = $this->isSSL ? "Direct PHP TLS Enabled" : "Pass-Through / Plain TCP Mode";
        $this->Log("Server initialized on " . PHP_OS . " ($modeNotice) at $Address:$Port");

        stream_set_blocking($socket, false);
        $this->Sockets[intval($socket)] = $socket;
        $this->socketMaster = $socket;

        $resolvedIp = gethostbyname($Address);
        if ($resolvedIp !== false) {
            $this->allowedIP[] = $resolvedIp;
        }
        $this->allowedIP[] = '::1';

        error_reporting($this->errorReport);
        set_time_limit($this->timeLimit);
        if ($this->implicitFlush) {
            ob_implicit_flush();
        }

        if (function_exists('pcntl_signal')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, [$this, 'stop']);
            pcntl_signal(SIGTERM, [$this, 'stop']);
        }
    }

    public function stop() {
        $this->Log("Shutting down server gracefully...");
        $this->running = false;
        foreach ($this->Sockets as $id => $socket) {
            if ($socket === $this->socketMaster) {
                continue;
            }
            $this->Close($id);
        }
        if (is_resource($this->socketMaster)) {
            @fclose($this->socketMaster);
        }
        unset($this->Sockets[intval($this->socketMaster)]);
    }

    private function isSecure(&$Address, &$port) {
        $secure = false;
        $arr = explode('://', $Address);

        if (count($arr) > 1) {
            if (strncasecmp($arr[0], 'ssl', 3) === 0 || strncasecmp($arr[0], 'wss', 3) === 0) {
                $Address = $arr[1];
                $secure = true;
                $port = '443';
            } else {
                $Address = $arr[1];
                $port = '80';
            }
        }

        $arr = explode(':', $Address);
        if (count($arr) > 1) {
            $Address = $arr[0];
            $port = $arr[1];
        }

        return $secure;
    }

    private function extractIPort($ipport) {
        if (empty($ipport)) {
            return (object) ['ip' => '0.0.0.0', 'port' => 0];
        }

        $ipport = trim($ipport);

        if (preg_match('/^\[([a-fA-F0-9:]+)\]:(\d+)$/', $ipport, $matches)) {
            return (object) ['ip' => $matches[1], 'port' => (int) $matches[2]];
        }

        $cleanIp = trim($ipport, '[]');
        if (filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return (object) ['ip' => $cleanIp, 'port' => 0];
        }

        $lastColon = strrpos($ipport, ':');
        if ($lastColon !== false) {
            $ip = substr($ipport, 0, $lastColon);
            $port = (int) substr($ipport, $lastColon + 1);
            return (object) ['ip' => $ip, 'port' => $port];
        }

        return (object) ['ip' => $ipport, 'port' => 0];
    }

    public function Start() {

        $this->Log("Starting server...");
        foreach ($this->allApps as $appName => $class) {
            $this->Log("Registered resource : $appName");
        }

        $pendingSSL = [];
        $startTime = time();

        while ($this->running) {
            $socketArrayRead = $this->Sockets;
            $socketArrayWrite = [];
            foreach ($this->writeBuffers as $wid => $wbuf) {
                if ($wbuf !== '' && isset($this->Sockets[$wid])) {
                    $socketArrayWrite[$wid] = $this->Sockets[$wid];
                }
            }
            $socketArrayWrite = $socketArrayWrite ?: null;
            $socketArrayExceptions = null;

            $ncon = @stream_select($socketArrayRead, $socketArrayWrite, $socketArrayExceptions, 1, 0);

            if ($ncon === false) {
                continue;
            }

            $currentTime = time();

            foreach ($pendingSSL as $pSocketID => $pStartTime) {
                if ($currentTime - $pStartTime > 3) {
                    $this->Log("Dropping socket #$pSocketID: TLS handshake timeout.");
                    unset($pendingSSL[$pSocketID]);
                    $this->Close($pSocketID);
                }
            }

            foreach ($this->Clients as $cid => $c) {
                if (!$c->Handshake && !isset($pendingSSL[$cid]) && $currentTime - $c->timeCreated > $this->handshakeTimeout) {
                    $this->Log("Dropping socket #$cid: handshake timeout.");
                    $this->Close($cid);
                }
            }

            if ($this->pingInterval > 0 && ($currentTime - $startTime) > $this->pingInterval) {
                if ($this->pingClients()) {
                    $this->Log("Ping Clients");
                }
                $startTime = $currentTime;
            }

            if ($ncon === 0) {
                continue;
            }

            if (is_array($socketArrayWrite)) {
                foreach ($socketArrayWrite as $wid => $wsock) {
                    $this->flushWriteBuffer($wid);
                }
            }

            foreach ($socketArrayRead as $Socket) {
                $SocketID = intval($Socket);

                if ($Socket === $this->socketMaster) {
                    $clientSocket = @stream_socket_accept($Socket, 0);
                    if (!is_resource($clientSocket)) {
                        $this->Log("Connection could not be established");
                        continue;
                    }

                    stream_set_blocking($clientSocket, false);
                    $SocketID = intval($clientSocket);
                    $ipport = stream_socket_get_name($clientSocket, true);
                    $ip = $this->extractIPort($ipport);

                    $this->Clients[$SocketID] = (object) [
                                'ID' => $SocketID,
                                'uuid' => '',
                                'clientType' => null,
                                'Handshake' => false,
                                'handshakeBuffer' => '',
                                'timeCreated' => time(),
                                'app' => NULL,
                                'ip' => $ip->ip ?? '0.0.0.0',
                                'peerIp' => $ip->ip ?? '0.0.0.0',
                                'fyi' => '',
                                'ident' => '',
                                'allowremote' => 'no',
                                'expectPong' => false,
                                'counted' => false,
                                'headers' => []
                    ];
                    $this->Sockets[$SocketID] = $clientSocket;
                    $this->writeBuffers[$SocketID] = '';
                    $this->cleanupFrameBuffers($SocketID);

                    if ($this->isSSL) {
                        $pendingSSL[$SocketID] = time();
                    }

                    $this->Log("New client connecting from $ipport on socket #$SocketID");
                    continue;
                }

                if (isset($pendingSSL[$SocketID])) {
                    $socket = $this->Sockets[$SocketID] ?? null;
                    if (!is_resource($socket)) {
                        unset($pendingSSL[$SocketID]);
                        $this->Close($SocketID);
                        continue;
                    }

                    while (openssl_error_string() !== false) {
                        
                    }

                    $cryptoResult = @stream_socket_enable_crypto(
                                    $socket,
                                    true,
                                    STREAM_CRYPTO_METHOD_TLS_SERVER | STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER
                            );

                    if ($cryptoResult === true) {
                        $this->Log("SSL/TLS Handshake successful on socket #$SocketID");
                        unset($pendingSSL[$SocketID]);
                        continue;
                    }

                    if ($cryptoResult === false) {
                        $sslErrors = [];
                        while ($msg = openssl_error_string()) {
                            $sslErrors[] = $msg;
                        }
                        $errLast = error_get_last();
                        $errDetail = !empty($sslErrors) ? implode("\r\n", $sslErrors) : ($errLast['message'] ?? 'Unknown OpenSSL error / Client sent non-SSL data');

                        $this->Log("SSL/TLS Handshake failed on socket #$SocketID: $errDetail");
                        unset($pendingSSL[$SocketID]);
                        $this->Close($SocketID);
                        continue;
                    }

                    continue;
                }

                if (!isset($this->Clients[$SocketID])) {
                    continue;
                }

                $Client = $this->Clients[$SocketID];

                if ($Client->Handshake) {
                    $frames = $this->readDecode($SocketID);

                    foreach ($frames as $frame) {
                        $opcode = $frame['opcode'];
                        $message = $frame['data'];

                        if ($this->extractMessage($SocketID, $opcode, $message) === false) {
                            if (!isset($this->Clients[$SocketID])) {
                                break;
                            }
                            continue;
                        }

                        if (($opcode === 1 || $opcode === 2) && $Client->app !== NULL) {
                            $Client->app->onData($SocketID, $message);
                            if (!isset($this->Clients[$SocketID])) {
                                break;
                            }
                            $this->Write($SocketID, json_encode((object) [
                                                'opcode' => 'next',
                                                'fyi' => $Client->fyi
                            ]));
                        }
                    }
                    continue;
                }

                $dataBuffer = fread($Socket, $this->bufferChunk);

                if ($dataBuffer === false || ($dataBuffer === '' && feof($Socket))) {
                    $this->onError($SocketID, "Client disconnected by Server - TCP connection lost");
                    $this->Close($Socket);
                    continue;
                }
                if ($dataBuffer === '') {
                    continue;
                }

                $Client->handshakeBuffer .= $dataBuffer;

                $headerEnd = strpos($Client->handshakeBuffer, "\r\n\r\n");
                if ($headerEnd === false) {
                    if (strlen($Client->handshakeBuffer) >= $this->maxHandshakeSize) {
                        $this->onError($SocketID, "Client handshake size limit exceeded");
                        $this->Close($Socket);
                    }
                    continue;
                }
                if ($headerEnd > $this->maxHandshakeSize) {
                    $this->onError($SocketID, "Client handshake size limit exceeded");
                    $this->Close($Socket);
                    continue;
                }

                $rest = substr($Client->handshakeBuffer, $headerEnd + 4);
                $head = substr($Client->handshakeBuffer, 0, $headerEnd + 4);

                if ($this->Handshake($Socket, $head) === false) {
                    if (isset($this->Clients[$SocketID])) {
                        $this->onError($SocketID, "Client handshake false");
                        $this->Close($Socket);
                    }
                    continue;
                }

                $Client->handshakeBuffer = '';
                if ($rest !== '') {
                    $this->buffers[$SocketID] = $rest;
                }

                $Client->ip = $this->getRealClientIP($SocketID);

                if ($this->specificChecks($SocketID) === false) {
                    continue;
                }

                $this->Log("Telling Client to start on #$SocketID");
                $uuid = $this->guidv4();
                $msg = (object) ['opcode' => 'ready', 'uuid' => $uuid];
                $this->Clients[$SocketID]->uuid = $uuid;
                $this->Write($SocketID, json_encode($msg));

                if ($Client->app !== NULL) {
                    $Client->app->onOpen($SocketID);
                }
            }
        }
    }

    public function Close($Socket) {
        if (is_int($Socket)) {
            $Socket = $this->Sockets[$Socket] ?? null;
        }

        if (!$Socket) {
            return false;
        }

        $SocketID = intval($Socket);

        if (isset($this->Clients[$SocketID])) {
            $this->onClose($SocketID);
        }

        if (is_resource($Socket)) {
            @stream_socket_shutdown($Socket, STREAM_SHUT_RDWR);
            @fclose($Socket);
        }

        if (isset($this->Clients[$SocketID])) {
            $client = $this->Clients[$SocketID];
            if ($client->counted) {
                $ip = $client->ip;
                if (isset($this->clientIPs[$ip])) {
                    $this->clientIPs[$ip]->count--;
                    if ($this->clientIPs[$ip]->count <= 0) {
                        unset($this->clientIPs[$ip]);
                    }
                }
            }
            unset($this->Clients[$SocketID]);
        }

        $this->cleanupFrameBuffers($SocketID);
        unset($this->Sockets[$SocketID], $this->writeBuffers[$SocketID]);
        return $SocketID;
    }

    private function extractMessage($SocketID, $opcode, $message) {
        $client = $this->Clients[$SocketID];
        $this->opcode = 1;

        if ($opcode === 10) {
            if ($client->expectPong === false) {
                $this->Log("Unsolicited Pong frame received from socket #$SocketID");
            } else {
                $this->Log("Expected Pong frame received from socket #$SocketID");
                $client->expectPong = false;
            }
            return false;
        }

        if ($opcode === 9) {
            $this->Log("Ping frame received from socket #$SocketID");
            $this->sendPong($SocketID, $message);
            return false;
        }

        if ($opcode === 8) {
            $this->Log("Connection Close frame received from socket #$SocketID");
            $code = strlen($message) >= 2 ? unpack('n', substr($message, 0, 2))[1] : 1000;
            $this->sendCloseFrame($SocketID, $code);
            $this->flushWriteBuffer($SocketID);
            $this->Close($SocketID);
            return false;
        }

        return true;
    }

    public final function Write($SocketID, $message, $opcode = null) {
        if (!isset($this->Sockets[$SocketID]) || !is_resource($this->Sockets[$SocketID])) {
            return false;
        }
        $m = $this->Encode($message, $opcode);
        $this->writeBuffers[$SocketID] = ($this->writeBuffers[$SocketID] ?? '') . $m;

        if (strlen($this->writeBuffers[$SocketID]) > $this->maxWriteBuffer) {
            $this->Log("Write buffer limit exceeded on socket #$SocketID - Closing");
            $this->Close($SocketID);
            return false;
        }

        return $this->flushWriteBuffer($SocketID) === false ? false : strlen($m);
    }

    private function flushWriteBuffer($SocketID) {
        $buf = $this->writeBuffers[$SocketID] ?? '';
        if ($buf === '') {
            return true;
        }
        $socket = $this->Sockets[$SocketID] ?? null;
        if (!is_resource($socket)) {
            return false;
        }
        $result = @fwrite($socket, $buf);
        if ($result === false || ($result === 0 && feof($socket))) {
            $this->Log("Write error on socket #$SocketID - Closing broken socket");
            $this->Close($SocketID);
            return false;
        }
        $this->writeBuffers[$SocketID] = (string) substr($buf, $result);
        return true;
    }

    public final function feedback($packet) {
        foreach ($this->Clients as $client) {
            if (($packet->uuid == $client->uuid && $client->clientType === 'websocket') ||
                    ($packet->ident != '' && $packet->ident == $client->ident)) {
                $this->Write($client->ID, json_encode($packet));
                return;
            }
        }
    }

    public final function echo($sockid, $packet) {
        $this->Write($sockid, json_encode($packet));
    }

    public final function broadCast($SocketID, $M) {
        foreach ($this->Clients as $id => $client) {
            if ($client->clientType !== 'websocket' || !$client->Handshake) {
                continue;
            }
            if ($SocketID == $client->ID) {
                continue;
            }
            if (isset($this->Sockets[$client->ID])) {
                $this->Write($client->ID, $M);
            }
        }
        return;
    }

    public final function pingClients() {
        $m = json_encode((object) ['opcode' => 'PING']);
        $nw = false;

        foreach ($this->Clients as $SocketID => $client) {
            if ($client->clientType !== 'websocket' || !$client->Handshake) {
                continue;
            }
            if ($client->expectPong === true) {
                $this->Log("Socket #$SocketID timed out (No PONG received). Closing.");
                $this->Close($SocketID);
                continue;
            }
            if (isset($this->Sockets[$client->ID])) {
                $this->Write($client->ID, $m);
                $client->expectPong = true;
                $nw = true;
            }
        }

        return $nw;
    }

    public final function registerResource($name, $app) {
        $this->allApps[$name] = $app;
        foreach (['registerServerMethods', 'onOpen', 'onData', 'onClose', 'onError'] as $method) {
            if (!method_exists($app, $method)) {
                $this->allApps[$name] = NULL;
                return false;
            }
        }
        $app->registerServerMethods($this);
        return true;
    }

    public function getRealClientIP($SocketID) {
        if (!isset($this->Clients[$SocketID])) {
            return '0.0.0.0';
        }

        $Client = $this->Clients[$SocketID];

        if (!empty($Client->headers['x-forwarded-for']) && in_array($Client->peerIp, $this->trustedProxies, true)) {
            $forwardedIps = explode(',', $Client->headers['x-forwarded-for']);
            $ip = trim($forwardedIps[0]);
            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : $Client->peerIp;
        }

        return $Client->peerIp;
    }

    private function specificChecks($SocketID) {
        $Client = $this->Clients[$SocketID];

        if (!empty($this->allowedOrigins) && $Client->clientType !== 'php') {
            $origin = $Client->headers['origin'] ?? null;
            if ($origin === null || !in_array($origin, $this->allowedOrigins, true)) {
                $this->Log("$SocketID, Rejected missing or invalid origin: " . ($origin ?? 'NONE'));
                $this->Close($SocketID);
                return false;
            }
        }

        if ($Client->app === NULL) {
            $this->Log("Application incomplete or does not exist; Telling Client to disconnect on #$SocketID");
            $this->Write($SocketID, json_encode((object) ['opcode' => 'close']));
            $this->Close($SocketID);
            return false;
        }

        if ($this->maxClients > 0) {
            $active = 0;
            foreach ($this->Clients as $c) {
                if ($c->Handshake) {
                    $active++;
                }
            }
            if ($active > $this->maxClients) {
                $msg = "Too many connections";
                $this->Log("$SocketID, $msg");
                $this->Write($SocketID, json_encode((object) ['opcode' => 'close', 'error' => $msg]));
                $this->Close($SocketID);
                return false;
            }
        }

        if ($Client->clientType === 'websocket') {
            if ($this->maxPerIP > 0) {
                $ip = $Client->ip;
                if (!isset($this->clientIPs[$ip])) {
                    $this->clientIPs[$ip] = (object) ['SocketId' => $SocketID, 'count' => 0];
                }
                $this->clientIPs[$ip]->count++;
                $Client->counted = true;
                if ($this->clientIPs[$ip]->count > $this->maxPerIP) {
                    $msg = "Too many connections from: $ip";
                    $this->Log("$SocketID, $msg");
                    $this->Write($SocketID, json_encode((object) ['opcode' => 'close', 'error' => $msg]));
                    $this->Close($SocketID);
                    return false;
                }
            }
        } elseif (count($this->allowedIP) > 0) {
            if (!in_array($Client->peerIp, $this->allowedIP, true)) {
                $this->Log("$SocketID, No connection allowed from: " . $Client->peerIp);
                $this->Close($SocketID);
                return false;
            }
        }

        return true;
    }

    public final function Log($m) {
        if ($this->logging) {
            $this->logging->log($m);
        }
    }

    public function guidv4() {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));

        $hmac = hash_hmac('sha256', $uuid, $this->serverSecret);
        return $uuid . '.' . $hmac;
    }

    protected function verifyUUID($uuHash) {
        $parts = explode('.', $uuHash);
        if (count($parts) !== 2) {
            return false;
        }

        $uuid = $parts[0];
        $hmac = $parts[1];

        $expectedHmac = hash_hmac('sha256', $uuid, $this->serverSecret);
        return hash_equals($expectedHmac, $hmac);
    }

    function onClose($SocketID) {
        $this->Log("Connection closed to socket #$SocketID");
        if (!isset($this->Clients[$SocketID]) || $this->Clients[$SocketID]->app === NULL) {
            return;
        }
        if (method_exists($this->Clients[$SocketID]->app, 'onClose')) {
            $this->Clients[$SocketID]->app->onClose($SocketID);
        }
    }

    function onError($SocketID, $message) {
        $this->Log("Socket $SocketID - " . $message);
        if (!isset($this->Clients[$SocketID]) || $this->Clients[$SocketID]->app === NULL) {
            return;
        }
        if (method_exists($this->Clients[$SocketID]->app, 'onError')) {
            $this->Clients[$SocketID]->app->onError($SocketID, $message);
        }
    }
}