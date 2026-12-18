<?php

declare(strict_types=1);

namespace MultiPOS\Infrastructure\ExchangeRate;

use MultiPOS\Domain\ExchangeRate\Contract\BcvRateProviderInterface;
use MultiPOS\Domain\Shared\Exception\DomainException;
use MultiPOS\Domain\Shared\ValueObject\ExchangeRate;

final readonly class HttpBcvRateProvider implements BcvRateProviderInterface
{
    public function __construct(
        private string $bcvUrl = 'https://www.bcv.org.ve/',
        private int $timeoutSeconds = 12,
    ) {}

    public function fetchOfficialUsdRate(): ExchangeRate
    {
        $ch = curl_init($this->bcvUrl);

        if ($ch === false) {
            throw new DomainException('No se pudo inicializar el cliente HTTP para consultar el BCV.', 'BCV_UNAVAILABLE');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $this->timeoutSeconds,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 MultiPOS2-BCV-Sync/1.0',
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (!is_string($response) || $httpCode < 200 || $httpCode >= 400) {
            throw new DomainException(
                sprintf('No se pudo consultar la tasa oficial del BCV (HTTP %d).', $httpCode),
                'BCV_UNAVAILABLE',
            );
        }

        return self::parseUsdRateFromHtml($response);
    }

    public static function parseUsdRateFromHtml(string $html): ExchangeRate
    {
        // Patron oficial en el bloque id="dolar" del portal BCV (acepta atributos como <strong class="strong-tb">)
        if (preg_match('/id=["\']dolar["\'].*?<strong\b[^>]*>\s*([0-9.,]+)\s*<\/strong>/is', $html, $matches) === 1) {
            return self::normalizeExtractedRate($matches[1]);
        }

        // Patron alternativo JSON (ej. API proxy interna)
        $json = json_decode($html, true);

        if (is_array($json) && isset($json['usd']) && (is_string($json['usd']) || is_numeric($json['usd']))) {
            return self::normalizeExtractedRate((string) $json['usd']);
        }

        throw new DomainException('No se pudo extraer el valor numerico USD de la respuesta del BCV.', 'BCV_PARSE_ERROR');
    }

    private static function normalizeExtractedRate(string $raw): ExchangeRate
    {
        $trimmed = trim($raw);

        // Si contiene coma decimal (formato venezolano: "937,35390000" o "1.234,5678")
        if (str_contains($trimmed, ',')) {
            $normalized = str_replace('.', '', $trimmed);
            $normalized = str_replace(',', '.', $normalized);
        } else {
            $normalized = $trimmed;
        }

        if (preg_match('/^(\d+)(?:\.(\d+))?$/', $normalized, $parts) !== 1) {
            throw new DomainException(sprintf('Formato numerico inesperado del BCV: "%s".', $raw), 'BCV_PARSE_ERROR');
        }

        $decimals = isset($parts[2]) ? substr($parts[2], 0, 4) : '0000';

        return ExchangeRate::fromDecimalString($parts[1] . '.' . $decimals);
    }
}
