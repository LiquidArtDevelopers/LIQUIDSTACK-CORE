<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

/** El router consulta esta previsión común sin abrir una sesión del aula. */
final class Weather
{
    private const SOURCE = 'https://api.open-meteo.com/v1/forecast?latitude=%s&longitude=%s'
        . '&daily=weather_code,temperature_2m_max,temperature_2m_min&timezone=Europe%%2FMadrid&forecast_days=7';
    private const ZONE = 'Europe/Madrid';

    public static function forecast(string $private, float $latitude, float $longitude): array
    {
        return self::at($private, new DateTimeImmutable(), static fn(): string => self::download(sprintf(self::SOURCE, $latitude, $longitude)));
    }

    private static function download(string $url): string
    {
        // Sin cookies, parámetros del visitante ni redirecciones a terceros.
        $context = stream_context_create(['http' => [
            'method' => 'GET', 'timeout' => 3, 'follow_location' => 0,
            'header' => "Accept: application/json\r\nConnection: close\r\n",
        ]]);
        $data = @file_get_contents($url, false, $context, 0, 65537);
        if ($data === false || strlen($data) > 65536 || !preg_match('~^HTTP/\S+ 200\b~', $http_response_header[0] ?? '')) {
            throw new RuntimeException('Weather source unavailable');
        }
        return $data;
    }

    /** @internal El reloj y la respuesta son sustituibles en las pruebas sin red. */
    public static function at(string $private, DateTimeImmutable $instant, Closure $download): array
    {
        if (!is_dir($private) && !@mkdir($private, 0700, true) && !is_dir($private)) {
            throw new RuntimeException('Weather storage unavailable');
        }
        $root = realpath($private);
        if (!$root || str_starts_with(strtolower($root . DIRECTORY_SEPARATOR), strtolower(dirname(__DIR__, 4) . DIRECTORY_SEPARATOR))) {
            throw new RuntimeException('Weather storage must be outside the project');
        }
        $file = $root . '/weather.json';
        $now = $instant->setTimezone(new DateTimeZone(self::ZONE));
        $cached = self::cached($file, $now);
        if ($cached && !$cached['stale']) {
            return $cached;
        }
        try {
            $source = json_decode($download(), true, 12, JSON_THROW_ON_ERROR);
            if (($source['timezone'] ?? '') !== self::ZONE) {
                throw new RuntimeException('Unexpected forecast timezone');
            }
            $days = self::days($source['daily'] ?? null, $now);
        } catch (RuntimeException | JsonException $failure) {
            if ($cached) {
                return $cached;
            }
            throw new RuntimeException('No forecast for today', 0, $failure);
        }

        $updatedAt = $now->format(DATE_ATOM);
        // Renombrar dentro de la misma carpeta impide que otra petición lea un JSON a medio escribir.
        $data = json_encode(['daily' => $source['daily'], 'updatedAt' => $updatedAt], JSON_THROW_ON_ERROR);
        $temp = $file . '.' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            if (@file_put_contents($temp, $data, LOCK_EX) === strlen($data)) {
                @rename($temp, $file);
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
        return ['days' => $days, 'stale' => false, 'updatedAt' => $updatedAt];
    }

    private static function cached(string $file, DateTimeImmutable $now): ?array
    {
        $raw = is_file($file) ? @file_get_contents($file, false, null, 0, 65537) : false;
        if (!$raw || strlen($raw) > 65536) {
            return null;
        }
        $record = json_decode($raw, true, 12);
        $stamp = $record['updatedAt'] ?? null;
        if (!is_string($stamp) || str_contains($stamp, "\0")) {
            return null;
        }
        $then = DateTimeImmutable::createFromFormat(DATE_ATOM, $stamp);
        if (!$then || $then->setTimezone($now->getTimezone())->format(DATE_ATOM) !== $stamp
            || $then->format('Y-m-d') !== $now->format('Y-m-d') || $then > $now) {
            return null;
        }
        try {
            $days = self::days($record['daily'] ?? null, $now);
        } catch (RuntimeException) {
            return null;
        }
        return ['days' => $days, 'stale' => $now->getTimestamp() - $then->getTimestamp() >= 1800, 'updatedAt' => $stamp];
    }

    private static function days(mixed $daily, DateTimeImmutable $now): array
    {
        foreach (['time', 'weather_code', 'temperature_2m_max', 'temperature_2m_min'] as $name) {
            $list = $daily[$name] ?? null;
            if (!is_array($list) || !array_is_list($list) || count($list) !== 7) {
                throw new RuntimeException('Incomplete forecast');
            }
        }
        $days = [];
        foreach ($daily['time'] as $i => $date) {
            $code = $daily['weather_code'][$i];
            $high = $daily['temperature_2m_max'][$i];
            $low = $daily['temperature_2m_min'][$i];
            if ($date !== $now->modify("+$i days")->format('Y-m-d') || !is_int($code) || $code < 0 || $code > 99
                || !(is_int($high) || is_float($high)) || !(is_int($low) || is_float($low))
                || $low < -90 || $high > 70 || $low > $high) {
                throw new RuntimeException('Invalid forecast day');
            }
            $days[] = ['date' => $date, 'code' => $code, 'max' => (int) round($high), 'min' => (int) round($low)];
        }
        return $days;
    }
}
