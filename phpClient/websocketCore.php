<?php

class websocketCore {

    public $prot, $connected = false, $ident, $socketMaster, $key, $expectedToken,
            $errorHandshake = '', $fin = true, $opcode = 1, $length = 0, $fromUUID, $timeout = 2;
    private int $maxPayloadSize = 10485760;
    private string $readBuffer = '';
    private string $secret = 'abc123';

    function __construct($Address, $ident = '', $secret = 'abc123') {
        $this->ident = $ident;
        $this->secret = $secret ?? (string) GetAllConfig::get('websocket.php_secret', '');

        $parts = explode('://', $Address, 2);
        $protocol = count($parts) > 1 ? strtolower($parts[0]) : 'tcp';
        $Address = count($parts) > 1 ? $parts[1] : $Address;

        $isSecure = ($protocol === 'ssl' || $protocol === 'wss');
        $defaultPort = $isSecure ? '443' : '80';
        $prot = $isSecure ? 'ssl://' : 'tcp://';

        $slash = strpos($Address, '/');
        $hostPort = $slash === false ? $Address : substr($Address, 0, $slash);
        $app = $slash === false ? '/' : substr($Address, $slash);

        if (preg_match('/^\[(.+)\](?::(\d+))?$/', $hostPort, $m)) {
            $host = $m[1];
            $port = $m[2] ?? $defaultPort;
            $hostHeader = '[' . $host . ']';
        } else {
            $pp = explode(':', $hostPort, 2);
            $host = $pp[0];
            $port = $pp[1] ?? $defaultPort;
            $hostHeader = $host;
        }
        if ($port !== $defaultPort) {
            $hostHeader .= ':' . $port;
        }

        // Security Fix #4: Explicit TLS context configuration
        $sslConfig = require __DIR__ . '/config.php';
        $contextOptions = [];
        if ($isSecure) {
            $contextOptions['ssl'] = [
                'verify_peer' => $sslConfig['ssl']['verify_peer'],
                'verify_peer_name' => $sslConfig['ssl']['verify_peer_name'],
                'allow_self_signed' => $sslConfig['ssl']['allow_self_signed'],
                'peer_name' => $host,
            ];

            if (!empty($sslConfig['ssl']['cafile'])) {
                $contextOptions['ssl']['cafile'] = $sslConfig['ssl']['cafile'];
            }
        }
        $context = stream_context_create($contextOptions);

        $errno = 0;
        $errstr = '';
        $target = strpos($host, ':') !== false ? "[$host]" : $host;
        $this->socketMaster = @stream_socket_client("$prot$target:$port", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $context);
        if (!$this->socketMaster) {
            $this->errorHandshake = "$errno $errstr";
            return $this->connected = false;
        }

        stream_set_timeout($this->socketMaster, $this->timeout);
        $this->connected = true;
        $this->prot = $prot;
        fwrite($this->socketMaster, $this->setHandshake($hostHeader, $app));

        $response = $this->readHandshakeResponse();
        if (!$this->getHandshake($response)) {
            error_log('websocketCore handshake failed: ' . substr($this->errorHandshake, 0, 500));
            $this->abort();
            return false;
        }
        return true;
    }

    final function writeSocket($message) {
        if (!$this->connected) {
            return;
        }
        $this->sendFrame($message, 1);
    }

    private function sendFrame($payload, $opcode) {
        $data = $this->encodeForServer($payload, $opcode);
        $total = strlen($data);
        $sent = 0;
        while ($sent < $total) {
            $w = @fwrite($this->socketMaster, substr($data, $sent));
            if ($w === false || $w === 0) {
                $this->abort();
                return;
            }
            $sent += $w;
        }
    }

    final function readSocket() {
        if (!$this->connected) {
            return '';
        }
        $message = '';
        $started = false;
        while (true) {
            $frame = $this->readFrame();
            if ($frame === null) {
                $this->abort();
                return '';
            }
            [$fin, $opcode, $data] = $frame;
            if ($opcode === 9) {
                $this->sendFrame(substr($data, 0, 125), 10);
                continue;
            }
            if ($opcode === 10) {
                continue;
            }
            if ($opcode === 8) {
                $this->silent();
                return '';
            }
            if ($opcode === 0) {
                if (!$started) {
                    $this->abort();
                    return '';
                }
            } elseif ($started) {
                $this->abort();
                return '';
            } else {
                $started = true;
            }
            $message .= $data;
            if (strlen($message) > $this->maxPayloadSize) {
                $this->abort();
                return '';
            }
            if ($fin) {
                $this->opcode = 1;
                return $message;
            }
        }
    }

    private function readFrame() {
        while (true) {
            $frame = $this->parseFrame();
            if ($frame === false) {
                return null;
            }
            if ($frame !== null) {
                return $frame;
            }
            $chunk = fread($this->socketMaster, 8192);
            if ($chunk === false || stream_get_meta_data($this->socketMaster)['timed_out'] || feof($this->socketMaster)) {
                return null;
            }
            if ($chunk === '') {
                continue;
            }
            $this->readBuffer .= $chunk;
        }
    }

    private function parseFrame() {
        $buf = $this->readBuffer;
        if (strlen($buf) < 2) {
            return null;
        }
        $b1 = ord($buf[0]);
        $b2 = ord($buf[1]);
        if (($b2 & 0x80) !== 0 || ($b1 & 0x70) !== 0) {
            return false;
        }
        $fin = ($b1 & 0x80) !== 0;
        $opcode = $b1 & 0x0F;
        $length = $b2 & 0x7F;
        $offset = 2;
        if ($length === 126) {
            if (strlen($buf) < 4) {
                return null;
            }
            $length = unpack('n', substr($buf, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buf) < 10) {
                return null;
            }
            $length = unpack('J', substr($buf, 2, 8))[1];
            $offset = 10;
        }
        if ($length < 0 || $length > $this->maxPayloadSize) {
            return false;
        }
        if ($opcode >= 8 && (!$fin || $length > 125)) {
            return false;
        }
        if (strlen($buf) < $offset + $length) {
            return null;
        }
        $this->readBuffer = substr($buf, $offset + $length);
        $this->length = $length;
        return [$fin, $opcode, substr($buf, $offset, $length)];
    }

    final function silent() {
        if (!$this->connected) {
            return;
        }
        $this->sendFrame(pack('n', 1000), 8);
        $this->abort();
    }

    private function abort() {
        if ($this->socketMaster) {
            @fclose($this->socketMaster);
        }
        $this->connected = false;
        $this->readBuffer = '';
    }

    private function setHandshake($hostHeader, $app = '/') {
        $hostHeader = str_replace(["\r", "\n"], '', $hostHeader);
        $app = '/' . ltrim(str_replace(["\r", "\n", ' '], '', $app), '/');
        $ident = str_replace(["\r", "\n"], '', (string) $this->ident);

        $this->key = random_bytes(16);
        $key = base64_encode($this->key);
        $this->expectedToken = base64_encode(sha1($key . "258EAFA5-E914-47DA-95CA-C5AB0DC85B11", true));
        $auth = hash_hmac('sha256', 'php-client', $this->secret);

        $req = [
            "GET $app HTTP/1.1",
            "Host: $hostHeader",
            "Upgrade: websocket",
            "Connection: Upgrade",
            "Sec-WebSocket-Key: $key",
            "Sec-WebSocket-Version: 13",
            "Client-Type: php",
            "Authorization: Bearer $auth",
            "Ident: $ident",
        ];
        return implode("\r\n", $req) . "\r\n\r\n";
    }

    private function getHandshake($Buffer) {
        if (!$Buffer) {
            return false;
        }
        $this->errorHandshake = $Buffer;
        $pos = strpos($Buffer, "\r\n\r\n");
        if ($pos === false) {
            return false;
        }
        $head = substr($Buffer, 0, $pos);
        $this->readBuffer = substr($Buffer, $pos + 4);

        if (stripos($head, "HTTP/1.1 101") !== 0) {
            return false;
        }
        $Headers = [];
        foreach (explode("\r\n", $head) as $Line) {
            if (strpos($Line, ':') !== false) {
                [$k, $v] = explode(':', $Line, 2);
                $Headers[strtolower(trim($k))] = trim($v);
            }
        }
        if (
                strcasecmp($Headers['upgrade'] ?? '', 'websocket') !== 0 ||
                stripos($Headers['connection'] ?? '', 'upgrade') === false ||
                !hash_equals($this->expectedToken, $Headers['sec-websocket-accept'] ?? '')
        ) {
            return false;
        }
        $this->errorHandshake = '';
        return true;
    }

    private function readHandshakeResponse(): string {
        $buffer = '';
        $startTime = time();
        while (!str_contains($buffer, "\r\n\r\n")) {
            if (feof($this->socketMaster) || strlen($buffer) > 16384) {
                break;
            }
            if ((time() - $startTime) >= $this->timeout) {
                break;
            }
            $chunk = fread($this->socketMaster, 1024);
            if ($chunk === false || $chunk === '') {
                usleep(5000);
                continue;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    final function encodeForServer($M, $opcode = 1) {
        $L = strlen($M);
        $firstByte = 0x80 | ($opcode & 0x0F);
        if ($L <= 125) {
            $header = pack('CC', $firstByte, $L | 128);
        } elseif ($L <= 65535) {
            $header = pack('CCn', $firstByte, 126 | 128, $L);
        } else {
            $header = pack('CCJ', $firstByte, 127 | 128, $L);
        }
        $mask = random_bytes(4);
        $key = str_repeat($mask, intdiv($L, 4) + 1);
        return $header . $mask . ($M ^ substr($key, 0, $L));
    }
}