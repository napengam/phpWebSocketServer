<?php

include __DIR__ . "/websocketCore.php";

class websocketPhp extends websocketCore {

    public $uuid = '', $fromUUID = '', $connected = false, $chunkSize = 0; // 6 * 1024;

    function __construct($Address, $myIdent = '') {
        if (!parent::__construct($Address, $myIdent)) {
            return;
        }
        $json = json_decode($this->readSocket());
        if (!isset($json->opcode) || $json->opcode !== 'ready') {
            $this->connected = false;
            return;
        }
        $this->fromUUID = $json->uuid; // assigned by server to this script
        $this->ident = $myIdent; // ident of other client
        $this->connected = true;
    }

    final function broadcast($message) {
        $this->talk(['opcode' => 'broadcast', 'message' => $message]);
    }

    final function feedback($message, $otherIdent = '') {
        if ($this->uuid || $otherIdent != '') { // send to client identfied by UUDI or $otherIdent
            $this->talk([
                'opcode' => 'feedback',
                'ident' => $otherIdent, // ident of another client
                'uuid' => $this->uuid, // uuid of anotehr client
                'message' => $message,
                'fromUUID' => $this->fromUUID]);
        }
    }

    final function talk($msg) {
        if ($this->connected === false) {
            return;
        }
        $json = json_encode((object) $msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_NUMERIC_CHECK);
        $len = strlen($json);

        if ($this->chunkSize <= 0 || $len <= $this->chunkSize) {
            $this->writeWait($json);
            return;
        }

        if ($this->writeWait('bufferON') === false) {
            return;
        }
        for ($j = 0; $j < $len; $j += $this->chunkSize) {
            if ($this->writeWait(substr($json, $j, $this->chunkSize)) === false) {
                return;
            }
        }
        $this->writeWait('bufferOFF');
    }

    final function writeWait($m) {
        if ($this->connected === false) {
            return false;
        }
        $this->writeSocket($m);
        $ack = json_decode((string) $this->readSocket());
        if (!isset($ack->opcode) || $ack->opcode !== 'next') {
            $this->silent();
            return false;
        }
        return true;
    }
}