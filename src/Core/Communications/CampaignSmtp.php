<?php

declare(strict_types=1);

namespace App\Core\Communications;

use PHPMailer\PHPMailer\SMTP;
use RuntimeException;
use SensitiveParameter;

/** Preserve the DATA outcome even when QUIT overwrites the last reply. */
class CampaignSmtp extends SMTP
{
    private string $result = 'failed';

    public function result(): string
    {
        return $this->result;
    }

    public function client_send(#[SensitiveParameter] $data, $command = '')
    {
        // Desde que intentamos escribir el punto final, repetir sin respuesta podría duplicar el mensaje.
        if ($command === 'DATA END') $this->result = 'uncertain';
        $written = parent::client_send($data, $command);
        if ($written !== strlen($data)) throw new RuntimeException('smtp.write_failed');
        return $written;
    }

    protected function readReply(): string
    {
        return parent::get_lines();
    }

    protected function get_lines()
    {
        $reply = $this->readReply();
        if ($this->state === 'QUIT' || $this->state === 'RSET') return $reply;

        // Exigir la línea final completa, también en respuestas multilínea.
        $code = preg_match('/\A(?<code>[245]\d\d)(?:-[^\r\n]*\r?\n\k<code>)*(?: [^\r\n]*)?\r?\n\z/', $reply, $m)
            ? (int) $m['code'] : 0;
        $this->result = match (true) {
            $code >= 500 => 'rejected',
            $code >= 400 => 'failed',
            $this->state === 'DATA END' => $code === 250 ? 'accepted' : 'uncertain',
            default => 'failed',
        };
        return $reply;
    }
}
