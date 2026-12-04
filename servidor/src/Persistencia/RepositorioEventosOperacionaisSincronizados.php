<?php

declare(strict_types=1);

namespace App\Persistencia;

use finfo;
use PDO;
use PDOException;
use RuntimeException;

require_once __DIR__ . "/../../../scripts/image_storage_path.php";

/**
 * Grava no Central o que o PC registrou durante a operação e que antes só
 * ficava na auditoria: ocorrências (manuais e automáticas), retornos de sacas,
 * fotos de falha e comandos dados no PC. Cada gravação é idempotente: o mesmo
 * evento reenviado devolve a linha já criada. A transação pertence ao chamador.
 */
final class RepositorioEventosOperacionaisSincronizados
{
    public const ACOES_OCORRENCIA = ["OCORRENCIA_REGISTRADA", "FALHA_SEM_LEITURA", "PRODUTO_INCORRETO"];
    private const TAMANHO_MAXIMO_IMAGEM = 10 * 1024 * 1024;
    private const STATUS_EVIDENCIA = ["PENDENTE", "CAPTURANDO", "CAPTURADA", "DESCARTADA", "ERRO"];
    private const MOTIVOS_EVIDENCIA = ["SEM_LEITURA", "PRODUTO_INCORRETO", "EXCESSO"];
    private const DESCRICOES_PADRAO = [
        "FALHA_SEM_LEITURA" => "Saco detectado pelo sensor sem código de barras válido.",
        "PRODUTO_INCORRETO" => "Produto lido não está previsto para o carregamento.",
    ];

    public function __construct(private readonly PDO $connection)
    {
    }

    /** Ocorrência do PC: manual (OCORRENCIA_REGISTRADA) ou automática (FALHA_SEM_LEITURA, PRODUTO_INCORRETO). */
    public function registrarOcorrencia(
        int $companyId,
        int $installationId,
        ?int $loadingId,
        int $sourceOccurrenceId,
        string $eventUuid,
        string $action,
        array $data,
    ): int {
        $existing = $this->ocorrenciaPorEvento($companyId, $eventUuid);
        if ($existing !== null) {
            // Reenvio: não desfaz uma troca posterior (LEITURA_ERRO_SUBSTITUIDA).
            return $existing;
        }

        $type = trim((string) ($data["occurrence_type"] ?? ""));
        if ($type === "") {
            $type = $action === "OCORRENCIA_REGISTRADA" ? trim((string) ($data["type"] ?? "")) : $action;
        }
        $type = mb_substr($type !== "" ? $type : "OCORRENCIA", 0, 80);
        $quantity = filter_var($data["quantity"] ?? 1, FILTER_VALIDATE_INT);
        $description = trim((string) ($data["description"] ?? ""));
        if ($description === "") {
            $description = self::DESCRICOES_PADRAO[$type] ?? "";
        }

        $insert = $this->connection->prepare(
            "INSERT INTO ocorrencias
             (company_id, carregamento_id, type, quantity, description, created_by, created_at,
              sync_event_uuid, source_installation_id, source_ocorrencia_id)
             VALUES (:company_id, :carregamento_id, :type, :quantity, :description, NULL,
                     COALESCE(:created_at, CURRENT_TIMESTAMP), :sync_event_uuid, :source_installation_id,
                     :source_ocorrencia_id)",
        );
        try {
            $insert->execute([
                "company_id" => $companyId,
                "carregamento_id" => $loadingId,
                "type" => $type,
                "quantity" => $quantity !== false && $quantity > 0 ? (int) $quantity : 1,
                "description" => $description !== "" ? $description : null,
                "created_at" => self::dataHora($data["created_at"] ?? null),
                "sync_event_uuid" => $eventUuid,
                "source_installation_id" => $installationId,
                "source_ocorrencia_id" => $sourceOccurrenceId > 0 ? $sourceOccurrenceId : null,
            ]);
        } catch (PDOException $exception) {
            $existing = self::duplicada($exception) ? $this->ocorrenciaPorEvento($companyId, $eventUuid) : null;
            if ($existing === null) {
                throw $exception;
            }
            return $existing;
        }

        return (int) $this->connection->lastInsertId();
    }

    /** Mesma troca do PC (vinculo_leitor.php): a falha da saca que recebeu o código válido sai das falhas. */
    public function neutralizarOcorrencias(int $companyId, int $installationId, array $sourceIds, string $note): int
    {
        $updated = 0;
        $neutralize = $this->connection->prepare(
            "UPDATE ocorrencias SET type = 'LEITURA_ERRO_SUBSTITUIDA', description = :note
             WHERE company_id = :company_id AND source_installation_id = :installation_id
               AND source_ocorrencia_id = :source_id AND type = 'FALHA_SEM_LEITURA'",
        );
        foreach (array_unique(array_map("intval", $sourceIds)) as $sourceId) {
            if ($sourceId <= 0) {
                continue;
            }
            $neutralize->execute([
                "note" => $note,
                "company_id" => $companyId,
                "installation_id" => $installationId,
                "source_id" => $sourceId,
            ]);
            $updated += $neutralize->rowCount();
        }
        return $updated;
    }

    /**
     * Leitura central correspondente à leitura do PC: pelo UUID do evento
     * LEITURA_REGISTRADA (PC novo) ou pelo id local gravado na auditoria (PC antigo).
     *
     * @return array{id:int,product_id:?int,barcode:?string}|null
     */
    public function localizarLeituraDeOrigem(
        int $companyId,
        int $loadingId,
        string $readingSyncUuid,
        int $sourceReadingId,
    ): ?array {
        if (preg_match('/^[a-f0-9-]{16,80}$/i', $readingSyncUuid) === 1) {
            $statement = $this->connection->prepare(
                "SELECT id, product_id, barcode FROM leituras
                 WHERE company_id = :company_id AND carregamento_id = :loading_id
                   AND sync_event_uuid = :sync_event_uuid LIMIT 1",
            );
            $statement->execute([
                "company_id" => $companyId,
                "loading_id" => $loadingId,
                "sync_event_uuid" => $readingSyncUuid,
            ]);
            $reading = $statement->fetch(PDO::FETCH_ASSOC);
            if ($reading !== false) {
                return self::leitura($reading);
            }
        }
        if ($sourceReadingId <= 0) {
            return null;
        }
        $statement = $this->connection->prepare(
            "SELECT l.id, l.product_id, l.barcode FROM leituras l
             JOIN logs_auditoria a
               ON a.company_id = l.company_id AND a.action = 'LEITURA_REGISTRADA'
              AND a.entity_type = 'leitura' AND a.entity_id = l.id
             WHERE l.company_id = :company_id AND l.carregamento_id = :loading_id
               AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.metadata, '$.aggregate_id')) AS UNSIGNED) = :source_reading_id
             ORDER BY l.id DESC LIMIT 1",
        );
        $statement->execute([
            "company_id" => $companyId,
            "loading_id" => $loadingId,
            "source_reading_id" => $sourceReadingId,
        ]);
        $reading = $statement->fetch(PDO::FETCH_ASSOC);

        return $reading === false ? null : self::leitura($reading);
    }

    /**
     * Retorno do PC (retornos.php): grava o retorno e a leitura RETORNO como o
     * PC grava, para a quantidade carregada do Central descontar a mesma saca.
     *
     * @param array{id:int,product_id:?int,barcode:?string}|null $reading
     */
    public function registrarRetorno(
        int $companyId,
        int $loadingId,
        string $eventUuid,
        array $data,
        ?array $reading,
    ): int {
        $existing = $this->retornoPorEvento($eventUuid, $loadingId);
        if ($existing !== null) {
            return $existing;
        }
        if ($reading !== null) {
            // Como no PC, uma leitura só pode ser retornada uma vez.
            $already = $this->connection->prepare(
                "SELECT id FROM retornos WHERE carregamento_id = :loading_id AND leitura_id = :reading_id LIMIT 1",
            );
            $already->execute(["loading_id" => $loadingId, "reading_id" => $reading["id"]]);
            $alreadyId = $already->fetchColumn();
            if ($alreadyId !== false) {
                return (int) $alreadyId;
            }
        }

        $productId = $reading["product_id"] ?? null;
        $barcode = $reading["barcode"] ?? null;
        if ($reading === null) {
            $productId = $this->produtoCentral($companyId, $data["product_id"] ?? null);
            $barcode = trim((string) ($data["barcode"] ?? "")) !== "" ? (string) $data["barcode"] : null;
        }
        $reason = trim((string) ($data["reason"] ?? ""));
        $createdAt = self::dataHora($data["created_at"] ?? null);

        $insert = $this->connection->prepare(
            "INSERT INTO retornos (carregamento_id, leitura_id, quantity, reason, created_by, created_at, sync_event_uuid)
             VALUES (:loading_id, :reading_id, 1, :reason, NULL, COALESCE(:created_at, CURRENT_TIMESTAMP), :sync_event_uuid)",
        );
        try {
            $insert->execute([
                "loading_id" => $loadingId,
                "reading_id" => $reading["id"] ?? null,
                "reason" => $reason !== "" ? mb_substr($reason, 0, 500) : null,
                "created_at" => $createdAt,
                "sync_event_uuid" => $eventUuid,
            ]);
        } catch (PDOException $exception) {
            $existing = self::duplicada($exception) ? $this->retornoPorEvento($eventUuid, $loadingId) : null;
            if ($existing === null) {
                throw $exception;
            }
            return $existing;
        }
        $returnId = (int) $this->connection->lastInsertId();
        $this->connection->prepare(
            "INSERT INTO leituras (company_id, carregamento_id, sync_event_uuid, product_id, barcode, attempt_number, result, read_at)
             VALUES (:company_id, :loading_id, :sync_event_uuid, :product_id, :barcode, 1, 'RETORNO', COALESCE(:read_at, CURRENT_TIMESTAMP))",
        )->execute([
            "company_id" => $companyId,
            "loading_id" => $loadingId,
            "sync_event_uuid" => $eventUuid,
            "product_id" => $productId,
            "barcode" => $barcode,
            "read_at" => $createdAt,
        ]);

        return $returnId;
    }

    /**
     * Foto de falha do PC (sem leitura, produto incorreto, excesso): espelha a
     * solicitação de evidência com o estado atual do PC e, quando a foto vem
     * junto, guarda o arquivo e a linha em imagens como o keyence_worker do PC.
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed>|null $image
     */
    public function registrarEvidencia(
        int $companyId,
        int $equipmentId,
        int $loadingId,
        array $request,
        ?array $image,
        ?string $imageBytes,
        string $storageRoot,
    ): ?int {
        $sensorEventUuid = trim((string) ($request["sensor_event_uuid"] ?? ""));
        if (preg_match('/^[a-f0-9-]{36}$/i', $sensorEventUuid) !== 1) {
            return null;
        }
        $sensor = $this->connection->prepare(
            "SELECT id FROM eventos_sensor
             WHERE event_uuid = :event_uuid AND carregamento_id = :loading_id AND equipment_id = :equipment_id LIMIT 1",
        );
        $sensor->execute([
            "event_uuid" => $sensorEventUuid,
            "loading_id" => $loadingId,
            "equipment_id" => $equipmentId,
        ]);
        $sensorEventId = $sensor->fetchColumn();
        if ($sensorEventId === false) {
            return null;
        }
        $sensorEventId = (int) $sensorEventId;
        $reason = strtoupper(trim((string) ($request["reason"] ?? "")));
        $reason = in_array($reason, self::MOTIVOS_EVIDENCIA, true) ? $reason : "SEM_LEITURA";
        $status = strtoupper(trim((string) ($request["status"] ?? "")));
        $status = in_array($status, self::STATUS_EVIDENCIA, true) ? $status : "PENDENTE";
        $sha256 = strtolower(trim((string) ($request["image_sha256"] ?? "")));
        $values = [
            "reason" => $reason,
            "status" => $status,
            "captured_at" => self::dataHora($request["captured_at"] ?? null),
            "image_sha256" => preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1 ? $sha256 : null,
            "error_message" => isset($request["error_message"]) && trim((string) $request["error_message"]) !== ""
                ? mb_substr((string) $request["error_message"], 0, 1000) : null,
        ];

        $find = $this->connection->prepare(
            "SELECT id FROM solicitacoes_imagens_evidencia WHERE sensor_event_id = :sensor_event_id LIMIT 1",
        );
        $find->execute(["sensor_event_id" => $sensorEventId]);
        $requestId = $find->fetchColumn();
        if ($requestId === false) {
            $this->connection->prepare(
                "INSERT INTO solicitacoes_imagens_evidencia
                 (sensor_event_id, carregamento_id, equipment_id, reason, status, requested_at, captured_at,
                  image_sha256, error_message)
                 VALUES (:sensor_event_id, :loading_id, :equipment_id, :reason, :status,
                         COALESCE(:requested_at, CURRENT_TIMESTAMP), :captured_at, :image_sha256, :error_message)",
            )->execute($values + [
                "sensor_event_id" => $sensorEventId,
                "loading_id" => $loadingId,
                "equipment_id" => $equipmentId,
                "requested_at" => self::dataHora($request["requested_at"] ?? null),
            ]);
            $requestId = (int) $this->connection->lastInsertId();
        } else {
            $requestId = (int) $requestId;
            $this->connection->prepare(
                "UPDATE solicitacoes_imagens_evidencia
                 SET reason = :reason, status = :status, captured_at = COALESCE(:captured_at, captured_at),
                     image_sha256 = COALESCE(:image_sha256, image_sha256), error_message = :error_message
                 WHERE id = :id",
            )->execute($values + ["id" => $requestId]);
        }

        if ($reason === "PRODUTO_INCORRETO") {
            // Mesma reclassificação do PC (leituras.php): a foto tirada como sem
            // leitura passa a ser a evidência do produto incorreto da mesma saca.
            $wrongReading = $this->leituraDaPassagem($loadingId, $sensorEventId, "PRODUTO_INCORRETO");
            $this->connection->prepare(
                "UPDATE imagens SET reason = 'PRODUTO_INCORRETO', reading_id = COALESCE(:reading_id, reading_id)
                 WHERE carregamento_id = :loading_id AND reason IN ('SEM_LEITURA', 'EXCESSO')
                   AND path LIKE :path_pattern",
            )->execute([
                "reading_id" => $wrongReading,
                "loading_id" => $loadingId,
                "path_pattern" => "%keyence-{$requestId}-%",
            ]);
        }

        if ($image !== null && $imageBytes !== null) {
            $imageReason = strtoupper(trim((string) ($image["reason"] ?? "")));
            $imageReason = in_array($imageReason, self::MOTIVOS_EVIDENCIA, true) ? $imageReason : $reason;
            $readingId = null;
            $reading = $this->localizarLeituraDeOrigem(
                $companyId,
                $loadingId,
                trim((string) ($image["reading_sync_event_uuid"] ?? "")),
                (int) ($image["reading_id"] ?? 0),
            );
            if ($reading !== null) {
                $readingId = $reading["id"];
            } elseif ($imageReason !== "EXCESSO") {
                $readingId = $this->leituraDaPassagem($loadingId, $sensorEventId, $imageReason);
            }
            $this->guardarImagem(
                $companyId,
                $equipmentId,
                $loadingId,
                $requestId,
                $imageReason,
                $readingId,
                strtolower(trim((string) ($image["sha256"] ?? ""))),
                self::dataHora($image["captured_at"] ?? null),
                $imageBytes,
                $storageRoot,
            );
        }

        return $requestId;
    }

    /**
     * Mesmo descarte do PC (vinculo_leitor.php) quando o ERROR da saca vira
     * código válido: a foto de sem leitura deixa de ser evidência obrigatória.
     * Sem isso o Central manteria uma captura que o PDF do PC não traz.
     */
    public function descartarEvidenciaSemLeitura(
        int $loadingId,
        int $equipmentId,
        string $sensorEventUuid,
        string $note,
    ): int {
        if (preg_match('/^[a-f0-9-]{36}$/i', $sensorEventUuid) !== 1) {
            return 0;
        }
        $discard = $this->connection->prepare(
            "UPDATE solicitacoes_imagens_evidencia
             SET status = 'DESCARTADA', error_message = :note
             WHERE carregamento_id = :loading_id AND reason = 'SEM_LEITURA'
               AND status IN ('PENDENTE', 'CAPTURANDO', 'ERRO', 'CAPTURADA')
               AND sensor_event_id = (
                 SELECT s.id FROM eventos_sensor s
                 WHERE s.event_uuid = :sensor_event_uuid AND s.carregamento_id = :sensor_loading_id
                   AND s.equipment_id = :equipment_id LIMIT 1
               )",
        );
        $discard->execute([
            "note" => $note,
            "loading_id" => $loadingId,
            "sensor_event_uuid" => $sensorEventUuid,
            "sensor_loading_id" => $loadingId,
            "equipment_id" => $equipmentId,
        ]);

        return $discard->rowCount();
    }

    /** Cópia concluída de um comando dado no PC, para o histórico do Central. */
    public function registrarComandoDoPc(
        int $companyId,
        int $installationId,
        int $equipmentId,
        int $loadingId,
        int $sourceCommandId,
        string $command,
        string $status,
        mixed $message,
        mixed $requestedAt,
        mixed $completedAt,
    ): ?int {
        $command = strtoupper(trim($command));
        if ($sourceCommandId <= 0 || preg_match('/\A[A-Z_]{1,48}\z/', $command) !== 1) {
            return null;
        }
        $status = in_array($status, ["APLICADO", "REJEITADO", "ERRO"], true) ? $status : "ERRO";
        $message = $message === null || trim((string) $message) === "" ? null : mb_substr((string) $message, 0, 1000);
        $find = $this->connection->prepare(
            "SELECT id FROM solicitacoes_comandos_clp
             WHERE company_id = :company_id AND source_installation_id = :installation_id
               AND source_command_id = :source_command_id LIMIT 1",
        );
        $findParameters = [
            "company_id" => $companyId,
            "installation_id" => $installationId,
            "source_command_id" => $sourceCommandId,
        ];
        $find->execute($findParameters);
        $existing = $find->fetchColumn();
        if ($existing !== false) {
            $this->connection->prepare(
                "UPDATE solicitacoes_comandos_clp
                 SET status = :status, response_message = :message,
                     completed_at = COALESCE(:completed_at, completed_at)
                 WHERE id = :id",
            )->execute([
                "status" => $status,
                "message" => $message,
                "completed_at" => self::dataHora($completedAt),
                "id" => (int) $existing,
            ]);
            return (int) $existing;
        }

        $insert = $this->connection->prepare(
            "INSERT INTO solicitacoes_comandos_clp
             (company_id, equipment_id, carregamento_id, command, status, requested_by, requested_at,
              completed_at, response_message, source_installation_id, source_command_id)
             VALUES (:company_id, :equipment_id, :loading_id, :command, :status, NULL,
                     COALESCE(:requested_at, CURRENT_TIMESTAMP), COALESCE(:completed_at, CURRENT_TIMESTAMP),
                     :message, :installation_id, :source_command_id)",
        );
        try {
            $insert->execute([
                "company_id" => $companyId,
                "equipment_id" => $equipmentId,
                "loading_id" => $loadingId,
                "command" => $command,
                "status" => $status,
                "requested_at" => self::dataHora($requestedAt),
                "completed_at" => self::dataHora($completedAt),
                "message" => $message,
                "installation_id" => $installationId,
                "source_command_id" => $sourceCommandId,
            ]);
        } catch (PDOException $exception) {
            if (!self::duplicada($exception)) {
                throw $exception;
            }
            $find->execute($findParameters);
            $existing = $find->fetchColumn();
            if ($existing === false) {
                throw $exception;
            }
            return (int) $existing;
        }

        return (int) $this->connection->lastInsertId();
    }

    private function guardarImagem(
        int $companyId,
        int $equipmentId,
        int $loadingId,
        int $requestId,
        string $reason,
        ?int $readingId,
        string $sha256,
        ?string $capturedAt,
        string $bytes,
        string $storageRoot,
    ): int {
        $size = strlen($bytes);
        if (preg_match('/\A[a-f0-9]{64}\z/', $sha256) !== 1 || !hash_equals($sha256, hash("sha256", $bytes))) {
            throw new RuntimeException("A foto de evidência recebida não confere com o hash informado pelo PC.");
        }
        if ($size < 1 || $size > self::TAMANHO_MAXIMO_IMAGEM
            || (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) !== "image/jpeg") {
            throw new RuntimeException("A foto de evidência recebida não é um JPEG válido.");
        }
        $relativeFolder = "company_{$companyId}/equipment_{$equipmentId}";
        $storedPath = $relativeFolder . "/keyence-{$requestId}-{$sha256}.jpg";

        $duplicate = $this->connection->prepare(
            "SELECT id FROM imagens WHERE carregamento_id = :loading_id AND path = :path LIMIT 1",
        );
        $duplicate->execute(["loading_id" => $loadingId, "path" => $storedPath]);
        $existingId = $duplicate->fetchColumn();
        if ($existingId !== false) {
            return (int) $existingId;
        }

        $folder = \trace_prepare_image_storage_directory($storageRoot, $relativeFolder);
        if ($folder === null) {
            throw new RuntimeException("Não foi possível preparar a pasta das fotos de evidência no Central.");
        }
        $destination = \trace_image_storage_path($storageRoot, $storedPath);
        if ($destination !== null) {
            if (hash_file("sha256", $destination) !== $sha256) {
                throw new RuntimeException("Nome da foto de evidência já ocupado por outro arquivo no Central.");
            }
        } else {
            $destination = $folder . DIRECTORY_SEPARATOR . basename($storedPath);
            $temporary = $destination . ".tmp-" . bin2hex(random_bytes(8));
            if (file_put_contents($temporary, $bytes, LOCK_EX) !== $size
                || !chmod($temporary, 0600) || !rename($temporary, $destination)) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
                throw new RuntimeException("Falha ao guardar a foto de evidência no Central.");
            }
        }

        $this->connection->prepare(
            "INSERT INTO imagens (company_id, carregamento_id, equipment_id, reading_id, path, reason, captured_at)
             VALUES (:company_id, :loading_id, :equipment_id, :reading_id, :path, :reason, COALESCE(:captured_at, CURRENT_TIMESTAMP))",
        )->execute([
            "company_id" => $companyId,
            "loading_id" => $loadingId,
            "equipment_id" => $equipmentId,
            "reading_id" => $readingId,
            "path" => $storedPath,
            "reason" => $reason,
            "captured_at" => $capturedAt,
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function leituraDaPassagem(int $loadingId, int $sensorEventId, string $result): ?int
    {
        $statement = $this->connection->prepare(
            "SELECT id FROM leituras
             WHERE carregamento_id = :loading_id AND sensor_event_id = :sensor_event_id AND result = :result
             ORDER BY id DESC LIMIT 1",
        );
        $statement->execute(["loading_id" => $loadingId, "sensor_event_id" => $sensorEventId, "result" => $result]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function produtoCentral(int $companyId, mixed $sourceProductId): ?int
    {
        $sourceProductId = filter_var($sourceProductId, FILTER_VALIDATE_INT);
        if ($sourceProductId === false || $sourceProductId <= 0) {
            return null;
        }
        $statement = $this->connection->prepare(
            "SELECT id FROM produtos WHERE company_id = :company_id AND remote_product_id = :source_product_id LIMIT 1",
        );
        $statement->execute(["company_id" => $companyId, "source_product_id" => $sourceProductId]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function ocorrenciaPorEvento(int $companyId, string $eventUuid): ?int
    {
        $statement = $this->connection->prepare(
            "SELECT id FROM ocorrencias WHERE company_id = :company_id AND sync_event_uuid = :sync_event_uuid LIMIT 1",
        );
        $statement->execute(["company_id" => $companyId, "sync_event_uuid" => $eventUuid]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function retornoPorEvento(string $eventUuid, int $loadingId): ?int
    {
        $statement = $this->connection->prepare(
            "SELECT id, carregamento_id FROM retornos WHERE sync_event_uuid = :sync_event_uuid LIMIT 1",
        );
        $statement->execute(["sync_event_uuid" => $eventUuid]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if ((int) $row["carregamento_id"] !== $loadingId) {
            throw new RuntimeException("O identificador do retorno já pertence a outro carregamento.");
        }

        return (int) $row["id"];
    }

    /** @return array{id:int,product_id:?int,barcode:?string} */
    private static function leitura(array $row): array
    {
        return [
            "id" => (int) $row["id"],
            "product_id" => $row["product_id"] === null ? null : (int) $row["product_id"],
            "barcode" => $row["barcode"] === null ? null : (string) $row["barcode"],
        ];
    }

    private static function dataHora(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ""));
        return preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/', $value) === 1
            ? str_replace("T", " ", $value)
            : null;
    }

    private static function duplicada(PDOException $exception): bool
    {
        return (string) $exception->getCode() === "23000"
            || (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }
}
