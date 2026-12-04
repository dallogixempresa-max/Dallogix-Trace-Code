<?php

declare(strict_types=1);

namespace App\Aplicacao;

/**
 * No PC, status_dispositivos guarda o último status gravado pelo processo do
 * dispositivo (gateway do CLP, sensor, leitor). Se o processo travar, a linha
 * continua 'ONLINE' com last_seen_at parado. Antes de enviar ao Central, um
 * ONLINE sem sinal recente vira OFFLINE, para que até um Central antigo (que
 * ignora age_ms) não mostre o dispositivo como ativo.
 */
final class FrescorHeartbeatDispositivo
{
    public static function statusParaEnvio(string $status, ?int $ageMs, int $staleSeconds): string
    {
        $status = strtoupper(trim($status));
        if ($status !== "ONLINE") {
            return $status;
        }
        if ($ageMs === null || $ageMs > max(1, $staleSeconds) * 1000) {
            return "OFFLINE";
        }
        return "ONLINE";
    }
}
