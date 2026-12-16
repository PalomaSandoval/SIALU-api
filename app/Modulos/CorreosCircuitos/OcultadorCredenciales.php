<?php

namespace App\Modulos\CorreosCircuitos;

/**
 * Limpia textos de error antes de guardarlos o mostrarlos: quita usuario y contraseña de SMTP/IMAP (también en
 * base64, que es como viajan en AUTH) y recorta la longitud.
 */
final class OcultadorCredenciales
{
    public static function clean(string $text, int $max = 1000): string
    {
        $secrets = [];
        foreach ([config('mail.mailers.smtp.password'), config('sialu.circuit_mail.imap.password')] as $s) {
            if (is_string($s) && $s !== '') {
                $secrets[$s] = '<secreto>';
                $secrets[base64_encode($s)] = '<secreto>';
            }
        }
        foreach ([config('mail.mailers.smtp.username'), config('sialu.circuit_mail.imap.username')] as $u) {
            if (is_string($u) && $u !== '') {
                $secrets[$u] = '<usuario>';
                $secrets[base64_encode($u)] = '<usuario>';
            }
        }
        // Las más largas primero, para no dejar fragmentos.
        uksort($secrets, fn ($a, $b) => strlen($b) <=> strlen($a));
        $text = strtr($text, $secrets);
        $text = preg_replace('/\b(AUTH(?:ENTICATE)?\s+(?:PLAIN|LOGIN|XOAUTH2))\s+\S+/i', '$1 <secreto>', $text) ?? '';
        $text = preg_replace('/[^\P{C}\n\t]/u', ' ', mb_convert_encoding($text, 'UTF-8', 'UTF-8')) ?? '';

        return mb_substr(trim($text), 0, $max);
    }
}
