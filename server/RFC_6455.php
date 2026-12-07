<?php

trait RFC_6455 {

    private $buffers = [];
    private $fragmentBuffer = [];
    private $fragmentOpcode = [];

    public function Encode($message, $opcode = null) {
        $opcode = $opcode ?? $this->opcode;
        $this->opcode = 1;
        $length = strlen($message);
        $first = chr(0x80 | ($opcode & 0x0F));
        if ($length <= 125) {
            return $first . chr($length) . $message;
        }
        if ($length <= 65535) {
            return $first . chr(126) . pack('n', $length) . $message;
        }
        return $first . chr(127) . pack('J', $length) . $message;
    }

    private function failClose($socketID, $code, $reason) {
        unset($this->buffers[$socketID], $this->fragmentBuffer[$socketID], $this->fragmentOpcode[$socketID]);
        return [['opcode' => 8, 'data' => pack('n', $code) . $reason]];
    }

    private function unmask($payload, $mask) {
        $len = strlen($payload);
        if ($len === 0) {
            return '';
        }
        $key = str_repeat($mask, intdiv($len, 4) + 1);
        return $payload ^ substr($key, 0, $len);
    }

    public function readDecode($socketID) {
        if (!isset($this->Sockets[$socketID])) {
            return [];
        }
        $socket = $this->Sockets[$socketID];
        $this->buffers[$socketID] ??= '';
        $this->fragmentBuffer[$socketID] ??= '';
        $this->fragmentOpcode[$socketID] ??= 0;

        $messages = [];
        $chunk = fread($socket, $this->bufferChunk);
        if ($chunk === false || ($chunk === '' && feof($socket))) {
            unset($this->buffers[$socketID], $this->fragmentBuffer[$socketID], $this->fragmentOpcode[$socketID]);
            return [['opcode' => 8, 'data' => '']];
        }
        if ($chunk === '') {
            return [];
        }

        $this->buffers[$socketID] .= $chunk;
        $buffer = &$this->buffers[$socketID];

        if (strlen($buffer) > $this->maxBufferSize + 14) {
            return $this->failClose($socketID, 1009, 'Buffer limit exceeded');
        }

        while (strlen($buffer) >= 2) {
            $b1 = ord($buffer[0]);
            $b2 = ord($buffer[1]);
            $fin = ($b1 & 128) !== 0;
            $opcode = $b1 & 15;
            $masked = ($b2 & 128) !== 0;
            $length = $b2 & 127;
            $offset = 2;

            if (($b1 & 0x70) !== 0) {
                return $this->failClose($socketID, 1002, 'RSV bits set');
            }
            if (!$masked) {
                return $this->failClose($socketID, 1002, 'Unmasked frame');
            }
            if (($opcode > 2 && $opcode < 8) || $opcode > 10) {
                return $this->failClose($socketID, 1002, 'Reserved opcode');
            }

            if ($length === 126) {
                if (strlen($buffer) < 4) {
                    break;
                }
                $length = unpack('n', substr($buffer, 2, 2))[1];
                $offset = 4;
            } elseif ($length === 127) {
                if (strlen($buffer) < 10) {
                    break;
                }
                $length = unpack('J', substr($buffer, 2, 8))[1];
                $offset = 10;
            }

            if ($length < 0 || $length > $this->maxBufferSize) {
                return $this->failClose($socketID, 1009, 'Frame too large');
            }
            if ($opcode >= 8 && ($length > 125 || !$fin)) {
                return $this->failClose($socketID, 1002, 'Invalid control frame');
            }
            if (strlen($buffer) < $offset + 4 + $length) {
                break;
            }

            $mask = substr($buffer, $offset, 4);
            $offset += 4;
            $data = $this->unmask(substr($buffer, $offset, $length), $mask);
            $buffer = substr($buffer, $offset + $length);

            if ($opcode >= 8) {
                $messages[] = ['opcode' => $opcode, 'data' => $data];
                continue;
            }

            if ($opcode === 0) {
                if ($this->fragmentOpcode[$socketID] === 0) {
                    return $this->failClose($socketID, 1002, 'Unexpected continuation');
                }
                $this->fragmentBuffer[$socketID] .= $data;
                if (strlen($this->fragmentBuffer[$socketID]) > $this->maxBufferSize) {
                    return $this->failClose($socketID, 1009, 'Fragment buffer limit exceeded');
                }
                if ($fin) {
                    $full = $this->fragmentBuffer[$socketID];
                    $fullOpcode = $this->fragmentOpcode[$socketID];
                    $this->fragmentBuffer[$socketID] = '';
                    $this->fragmentOpcode[$socketID] = 0;
                    if ($fullOpcode === 1 && !mb_check_encoding($full, 'UTF-8')) {
                        return $this->failClose($socketID, 1007, 'Invalid UTF-8');
                    }
                    $messages[] = ['opcode' => $fullOpcode, 'data' => $full];
                }
                continue;
            }

            if ($this->fragmentOpcode[$socketID] !== 0) {
                return $this->failClose($socketID, 1002, 'New data frame during fragmentation');
            }
            if (!$fin) {
                $this->fragmentOpcode[$socketID] = $opcode;
                $this->fragmentBuffer[$socketID] = $data;
                continue;
            }
            if ($opcode === 1 && !mb_check_encoding($data, 'UTF-8')) {
                return $this->failClose($socketID, 1007, 'Invalid UTF-8');
            }
            $messages[] = ['opcode' => $opcode, 'data' => $data];
        }

        return $messages;
    }

    protected function Handshake($Socket, $Buffer) {
        $SocketID = intval($Socket);
        $Client = $this->Clients[$SocketID];
        $Headers = [];
        $bad = "HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n";
        $headerEnd = strpos($Buffer, "\r\n\r\n");
        $head = $headerEnd === false ? $Buffer : substr($Buffer, 0, $headerEnd);
        $lines = explode("\r\n", $head);
        $request = array_shift($lines);

        if (!preg_match('#^GET (\S+) HTTP/1\.1$#', $request, $m)) {
            $this->sendErrorResponse($Socket, $SocketID, $bad, "Invalid request line");
            return false;
        }
        $path = parse_url($m[1], PHP_URL_PATH);
        $Headers['get'] = is_string($path) && $path !== '' ? $path : '/';

        foreach ($lines as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$key, $value] = explode(':', $line, 2);
            $key = strtolower(trim($key));
            if ($key === 'get') {
                continue;
            }
            if (isset($Headers[$key])) {
                $this->sendErrorResponse($Socket, $SocketID, $bad, "Duplicate header: $key");
                return false;
            }
            $Headers[$key] = trim($value);
        }
        $Client->headers = $Headers;
        $this->Log("Handshake: " . $Headers['get']);

        foreach (['host', 'sec-websocket-key', 'upgrade', 'connection', 'sec-websocket-version'] as $key) {
            if (!isset($Headers[$key])) {
                $this->sendErrorResponse($Socket, $SocketID, $bad, "Missing header: $key");
                return false;
            }
        }
        if (strtolower($Headers['upgrade']) !== 'websocket' || stripos($Headers['connection'], 'upgrade') === false) {
            $this->sendErrorResponse($Socket, $SocketID, $bad, "Invalid upgrade");
            return false;
        }
        if ($Headers['sec-websocket-version'] !== '13') {
            $this->sendErrorResponse($Socket, $SocketID, "HTTP/1.1 426 Upgrade Required\r\nSec-WebSocket-Version: 13\r\nConnection: close\r\n\r\n", "Invalid version");
            return false;
        }
        $keyRaw = base64_decode($Headers['sec-websocket-key'], true);
        if ($keyRaw === false || strlen($keyRaw) !== 16) {
            $this->sendErrorResponse($Socket, $SocketID, $bad, "Invalid key");
            return false;
        }

        $unauthorized = "HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n";
        $clientType = (strcasecmp($Headers['client-type'] ?? '', 'php') === 0) ? 'php' : 'websocket';
        if ($clientType === 'php') {
            if (!$this->verifyPhpClient($Headers['authorization'] ?? '')) {
                $this->sendErrorResponse($Socket, $SocketID, $unauthorized, "php client unauthorized");
                return false;
            }
        } elseif (SessionAuthHandler::authenticateClient($Headers['cookie'] ?? '') === false) {
            $this->sendErrorResponse($Socket, $SocketID, $unauthorized, "unauthorized");
            return false;
        }

        $accept = base64_encode(sha1($Headers['sec-websocket-key'] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        fwrite($Socket, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: $accept\r\n\r\n");

        $Client->clientType = $clientType;
        $Client->ident = $Headers['ident'] ?? '';
        $Client->allowremote = $Headers['allowremote'] ?? 'no';
        $Client->Handshake = true;
        $Client->app = $this->allApps[$Headers['get']] ?? null;
        $this->Log('ClientType: ' . $clientType);
        return true;
    }

    private function verifyPhpClient($authorization) {
        if ($this->phpClientSecret === '' || stripos($authorization, 'Bearer ') !== 0) {
            return false;
        }
        $token = trim(substr($authorization, 7));
        $expected = hash_hmac('sha256', 'php-client', $this->phpClientSecret);
        return hash_equals($expected, $token);
    }

    private function sendErrorResponse($Socket, $SocketID, $message, $logMessage) {
        @fwrite($Socket, $message);
        $this->onError($SocketID, "Handshake aborted - $logMessage");
        $this->Close($Socket);
    }

    public function sendPong($socketID, $payload = '') {
        $this->Write($socketID, substr($payload, 0, 125), 10);
    }

    public function sendCloseFrame($socketID, $code = 1000, $reason = '') {
        $this->Write($socketID, pack('n', $code) . substr($reason, 0, 120), 8);
    }

    private function cleanupFrameBuffers($socketID) {
        unset($this->buffers[$socketID], $this->fragmentBuffer[$socketID], $this->fragmentOpcode[$socketID]);
    }
}