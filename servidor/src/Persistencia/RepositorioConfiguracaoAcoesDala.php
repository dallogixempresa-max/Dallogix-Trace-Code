<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;
use RuntimeException;

/**
 * Ações e gatilhos da Dala sincronizados nos dois sentidos.
 *
 * A configuração viaja inteira (estado completo), com as ações identificadas
 * pelo comando e os gatilhos pelo evento, porque os IDs do PC e do Central são
 * diferentes. A revisão (equipamentos.acoes_revisao, migration 090) decide qual
 * lado vale:
 * - Central: 0 = ainda não conhece a configuração do PC; toda mudança soma 1;
 *   acoes_revisao_admin guarda a revisão da última mudança do administrador.
 * - PC: acoes_revisao guarda a última revisão do Central que ele aplicou.
 */
final class RepositorioConfiguracaoAcoesDala
{
    public const EVENTO_PC = "ACOES_DALA_SINCRONIZADAS";
    public const TIPO_AGREGADO = "acoes_dala";

    private const COMANDOS = ["INICIAR_CARREGAMENTO", "PAUSAR_CARREGAMENTO", "REVERSAO_ATIVAR", "REVERSAO_DESATIVAR"];
    private const CORES = ["VERDE", "VERMELHO", "CINZA", "AMBAR", "AZUL"];
    private const MODOS = ["INCREMENTAL", "DECREMENTAL", "DIRETO"];
    /** A meta só avisa; a esteira é parada pelo operador (migration 075). */
    private const GATILHOS_SEMPRE_INATIVOS = ["QUANTIDADE_PLANEJADA_ATINGIDA"];

    public function __construct(private readonly PDO $connection)
    {
    }

    /** @return array{acoes:list<array<string,mixed>>,gatilhos:list<array<string,mixed>>} */
    public function exportar(int $companyId, int $equipmentId): array
    {
        $actions = $this->connection->prepare(
            "SELECT comando, rotulo, cor, visivel, modo, ordem FROM acoes_dala
             WHERE company_id = :company_id AND equipment_id = :equipment_id
             ORDER BY ordem, id",
        );
        $actions->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
        $triggers = $this->connection->prepare(
            "SELECT g.evento, a.comando AS acao_comando, g.ativo
             FROM gatilhos_dala g LEFT JOIN acoes_dala a ON a.id = g.acao_id
             WHERE g.company_id = :company_id AND g.equipment_id = :equipment_id
             ORDER BY g.evento",
        );
        $triggers->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);

        return [
            "acoes" => array_map(static fn (array $row): array => [
                "comando" => (string) $row["comando"],
                "rotulo" => (string) $row["rotulo"],
                "cor" => (string) $row["cor"],
                "visivel" => (int) $row["visivel"] === 1 ? 1 : 0,
                "modo" => (string) $row["modo"],
                "ordem" => (int) $row["ordem"],
            ], $actions->fetchAll(PDO::FETCH_ASSOC)),
            "gatilhos" => array_map(static fn (array $row): array => [
                "evento" => (string) $row["evento"],
                "acao_comando" => $row["acao_comando"] === null ? null : (string) $row["acao_comando"],
                "ativo" => (int) $row["ativo"] === 1 ? 1 : 0,
            ], $triggers->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    /**
     * Substitui as ações da Dala pelas recebidas e atualiza os gatilhos.
     * Só escreve o que mudou (o instantâneo chega a cada ~1 s).
     *
     * @param array<string,mixed> $config
     * @return bool se algo mudou
     */
    public function aplicar(int $companyId, int $equipmentId, array $config): bool
    {
        $actions = $this->validarAcoes($config["acoes"] ?? null);
        $triggers = $this->validarGatilhos($config["gatilhos"] ?? null);
        $changed = false;

        $current = $this->connection->prepare(
            "SELECT id, comando, rotulo, cor, visivel, modo, ordem FROM acoes_dala
             WHERE company_id = :company_id AND equipment_id = :equipment_id",
        );
        $current->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
        $byCommand = [];
        foreach ($current->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byCommand[(string) $row["comando"]] = $row;
        }

        $delete = $this->connection->prepare(
            "DELETE FROM acoes_dala WHERE id = :id AND company_id = :company_id AND equipment_id = :equipment_id",
        );
        foreach ($byCommand as $command => $row) {
            if (!isset($actions[$command])) {
                // O gatilho que usava a ação fica sem ação (mesmo efeito do
                // ON DELETE SET NULL do MySQL, explícito para não depender dele).
                $this->connection->prepare(
                    "UPDATE gatilhos_dala SET acao_id = NULL WHERE acao_id = :acao_id AND equipment_id = :equipment_id",
                )->execute(["acao_id" => (int) $row["id"], "equipment_id" => $equipmentId]);
                $delete->execute(["id" => (int) $row["id"], "company_id" => $companyId, "equipment_id" => $equipmentId]);
                unset($byCommand[$command]);
                $changed = true;
            }
        }

        $update = $this->connection->prepare(
            "UPDATE acoes_dala SET rotulo = :rotulo, cor = :cor, visivel = :visivel, modo = :modo, ordem = :ordem
             WHERE id = :id AND company_id = :company_id AND equipment_id = :equipment_id",
        );
        $insert = $this->connection->prepare(
            "INSERT INTO acoes_dala (company_id, equipment_id, comando, rotulo, cor, visivel, modo, ordem)
             VALUES (:company_id, :equipment_id, :comando, :rotulo, :cor, :visivel, :modo, :ordem)",
        );
        $actionIds = [];
        foreach ($actions as $command => $action) {
            $row = $byCommand[$command] ?? null;
            if ($row === null) {
                $insert->execute(["company_id" => $companyId, "equipment_id" => $equipmentId, "comando" => $command] + $action);
                $actionIds[$command] = (int) $this->connection->lastInsertId();
                $changed = true;
                continue;
            }
            $actionIds[$command] = (int) $row["id"];
            if (
                (string) $row["rotulo"] !== $action["rotulo"]
                || (string) $row["cor"] !== $action["cor"]
                || (int) $row["visivel"] !== $action["visivel"]
                || (string) $row["modo"] !== $action["modo"]
                || (int) $row["ordem"] !== $action["ordem"]
            ) {
                $update->execute(["id" => (int) $row["id"], "company_id" => $companyId, "equipment_id" => $equipmentId] + $action);
                $changed = true;
            }
        }

        $currentTriggers = $this->connection->prepare(
            "SELECT id, evento, acao_id, ativo FROM gatilhos_dala
             WHERE company_id = :company_id AND equipment_id = :equipment_id",
        );
        $currentTriggers->execute(["company_id" => $companyId, "equipment_id" => $equipmentId]);
        $triggersByEvent = [];
        foreach ($currentTriggers->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $triggersByEvent[(string) $row["evento"]] = $row;
        }
        $updateTrigger = $this->connection->prepare(
            "UPDATE gatilhos_dala SET acao_id = :acao_id, ativo = :ativo
             WHERE id = :id AND company_id = :company_id AND equipment_id = :equipment_id",
        );
        $insertTrigger = $this->connection->prepare(
            "INSERT INTO gatilhos_dala (company_id, equipment_id, evento, acao_id, ativo)
             VALUES (:company_id, :equipment_id, :evento, :acao_id, :ativo)",
        );
        foreach ($triggers as $event => $trigger) {
            $actionId = $trigger["acao_comando"] === null ? null : ($actionIds[$trigger["acao_comando"]] ?? null);
            $row = $triggersByEvent[$event] ?? null;
            if ($row === null) {
                $insertTrigger->execute([
                    "company_id" => $companyId,
                    "equipment_id" => $equipmentId,
                    "evento" => $event,
                    "acao_id" => $actionId,
                    "ativo" => $trigger["ativo"],
                ]);
                $changed = true;
                continue;
            }
            $currentActionId = $row["acao_id"] === null ? null : (int) $row["acao_id"];
            if ($currentActionId !== $actionId || (int) $row["ativo"] !== $trigger["ativo"]) {
                $updateTrigger->execute([
                    "acao_id" => $actionId,
                    "ativo" => $trigger["ativo"],
                    "id" => (int) $row["id"],
                    "company_id" => $companyId,
                    "equipment_id" => $equipmentId,
                ]);
                $changed = true;
            }
        }

        return $changed;
    }

    /** @return array{revisao:int,revisao_admin:int} */
    public function revisoes(int $companyId, int $equipmentId): array
    {
        $statement = $this->connection->prepare(
            "SELECT acoes_revisao, acoes_revisao_admin FROM equipamentos
             WHERE id = :id AND company_id = :company_id LIMIT 1",
        );
        $statement->execute(["id" => $equipmentId, "company_id" => $companyId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            "revisao" => (int) ($row["acoes_revisao"] ?? 0),
            "revisao_admin" => (int) ($row["acoes_revisao_admin"] ?? 0),
        ];
    }

    /** Central: o administrador mudou ações ou gatilhos da Dala. */
    public function registrarMudancaDoAdministrador(int $companyId, int $equipmentId): void
    {
        // Dois comandos: o MySQL avalia as atribuições de um UPDATE em ordem
        // (já com o valor novo) e o SQLite não; assim o resultado é o mesmo.
        $this->connection->prepare(
            "UPDATE equipamentos SET acoes_revisao = acoes_revisao + 1
             WHERE id = :id AND company_id = :company_id",
        )->execute(["id" => $equipmentId, "company_id" => $companyId]);
        $this->connection->prepare(
            "UPDATE equipamentos SET acoes_revisao_admin = acoes_revisao
             WHERE id = :id AND company_id = :company_id",
        )->execute(["id" => $equipmentId, "company_id" => $companyId]);
    }

    /**
     * Central: aplica a configuração enviada pelo PC, a menos que o admin
     * tenha mudado a configuração depois da revisão em que o PC se baseou.
     *
     * @param array<string,mixed> $data
     * @return bool se a configuração do PC foi aplicada
     */
    public function aplicarDoPc(int $companyId, int $equipmentId, array $data): bool
    {
        $baseRevision = filter_var($data["base_revisao"] ?? 0, FILTER_VALIDATE_INT);
        $baseRevision = $baseRevision === false ? 0 : max(0, (int) $baseRevision);
        $revisions = $this->revisoes($companyId, $equipmentId);
        if ($revisions["revisao_admin"] > $baseRevision) {
            return false;
        }
        try {
            $this->aplicar($companyId, $equipmentId, $data);
        } catch (RuntimeException $exception) {
            // A validação vem antes de qualquer escrita. Sem somar a revisão,
            // o Central continuaria em 0 e o PC reenviaria a configuração a
            // cada instantâneo; com ela, o PC passa a receber a do Central.
            $this->connection->prepare(
                "UPDATE equipamentos SET acoes_revisao = acoes_revisao + 1
                 WHERE id = :id AND company_id = :company_id",
            )->execute(["id" => $equipmentId, "company_id" => $companyId]);
            throw $exception;
        }
        $this->connection->prepare(
            "UPDATE equipamentos SET acoes_revisao = acoes_revisao + 1
             WHERE id = :id AND company_id = :company_id",
        )->execute(["id" => $equipmentId, "company_id" => $companyId]);
        return true;
    }

    /** Central: bloco "acoes_dala" do instantâneo da Dala vinculada ao PC. */
    public function paraInstantaneo(int $companyId, int $equipmentId): array
    {
        return ["equipment_id" => $equipmentId, "revisao" => $this->revisoes($companyId, $equipmentId)["revisao"]]
            + $this->exportar($companyId, $equipmentId);
    }

    /**
     * PC: aplica o bloco do instantâneo. Com evento local pendente nada muda
     * (o Central ainda vai receber a mudança do PC). Revisão 0 no Central quer
     * dizer que ele ainda não conhece a configuração do PC: o PC envia a sua.
     *
     * @param array<string,mixed> $snapshotBlock
     * @return string "pendente" | "enviada" | "aplicada" | "atual"
     */
    public function sincronizarNoPc(
        int $companyId,
        int $localEquipmentId,
        string $equipmentCode,
        array $snapshotBlock,
        RepositorioFilaSincronizacao $fila,
    ): string {
        if ($fila->possuiEventoPendente($companyId, self::TIPO_AGREGADO, $localEquipmentId)) {
            return "pendente";
        }
        $centralRevision = max(0, (int) ($snapshotBlock["revisao"] ?? 0));
        if ($centralRevision === 0) {
            // Dala nova (ou excluída e recriada no Central): a revisão local de
            // outra Dala não vale mais. Zera antes de enviar, para o PC partir
            // da revisão 0 e receber as próximas mudanças do administrador.
            $this->connection->prepare(
                "UPDATE equipamentos SET acoes_revisao = 0 WHERE id = :id AND company_id = :company_id",
            )->execute(["id" => $localEquipmentId, "company_id" => $companyId]);
            $this->enfileirarConfiguracaoDoPc($companyId, $localEquipmentId, $equipmentCode);
            return "enviada";
        }
        // Diferente (não só maior): revinculado a uma Dala recriada, a revisão
        // do Central recomeça abaixo da última aplicada no PC.
        $localRevision = $this->revisoes($companyId, $localEquipmentId)["revisao"];
        if ($centralRevision === $localRevision) {
            return "atual";
        }
        $markApplied = $this->connection->prepare(
            "UPDATE equipamentos SET acoes_revisao = :revisao WHERE id = :id AND company_id = :company_id",
        );
        try {
            $this->aplicar($companyId, $localEquipmentId, $snapshotBlock);
        } catch (RuntimeException $exception) {
            // Configuração que este PC não aceita (ex.: comando de um Central
            // mais novo). A validação vem antes de qualquer escrita: o PC
            // mantém a sua e não tenta de novo a mesma revisão a cada segundo.
            $markApplied->execute(["revisao" => $centralRevision, "id" => $localEquipmentId, "company_id" => $companyId]);
            throw $exception;
        }
        $markApplied->execute(["revisao" => $centralRevision, "id" => $localEquipmentId, "company_id" => $companyId]);
        return "aplicada";
    }

    /** PC: coloca na fila a configuração local completa para o Central. */
    public function enfileirarConfiguracaoDoPc(int $companyId, int $localEquipmentId, string $equipmentCode): void
    {
        $data = [
            "equipment_code" => $equipmentCode,
            "base_revisao" => $this->revisoes($companyId, $localEquipmentId)["revisao"],
        ] + $this->exportar($companyId, $localEquipmentId);
        $payload = json_encode(
            [
                "action" => self::EVENTO_PC,
                "entity_type" => self::TIPO_AGREGADO,
                "entity_id" => $localEquipmentId,
                "data" => $data,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $this->connection->prepare(
            "INSERT INTO fila_sincronizacao (company_id, event_uuid, aggregate_type, aggregate_id, payload)
             VALUES (:company_id, :event_uuid, :aggregate_type, :aggregate_id, :payload)",
        )->execute([
            "company_id" => $companyId,
            "event_uuid" => self::uuidV4(),
            "aggregate_type" => self::TIPO_AGREGADO,
            "aggregate_id" => $localEquipmentId,
            "payload" => $payload,
        ]);
    }

    /** @return array<string,array{rotulo:string,cor:string,visivel:int,modo:string,ordem:int}> */
    private function validarAcoes(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new RuntimeException("Configuração de ações da Dala inválida.");
        }
        $actions = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                throw new RuntimeException("Configuração de ações da Dala inválida.");
            }
            $command = strtoupper(trim((string) ($item["comando"] ?? "")));
            $label = trim((string) ($item["rotulo"] ?? ""));
            $color = strtoupper(trim((string) ($item["cor"] ?? "CINZA")));
            $mode = strtoupper(trim((string) ($item["modo"] ?? "DIRETO")));
            $order = filter_var($item["ordem"] ?? 1, FILTER_VALIDATE_INT);
            if (
                !in_array($command, self::COMANDOS, true)
                || $label === "" || mb_strlen($label) > 80
                || !in_array($color, self::CORES, true)
                || !in_array($mode, self::MODOS, true)
                || isset($actions[$command])
            ) {
                throw new RuntimeException("Configuração de ações da Dala inválida.");
            }
            $actions[$command] = [
                "rotulo" => $label,
                "cor" => $color,
                "visivel" => !empty($item["visivel"]) ? 1 : 0,
                "modo" => $mode,
                "ordem" => $order === false ? 1 : max(1, (int) $order),
            ];
        }
        return $actions;
    }

    /** @return array<string,array{acao_comando:?string,ativo:int}> */
    private function validarGatilhos(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw new RuntimeException("Configuração de gatilhos da Dala inválida.");
        }
        $triggers = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                throw new RuntimeException("Configuração de gatilhos da Dala inválida.");
            }
            $event = strtoupper(trim((string) ($item["evento"] ?? "")));
            $command = $item["acao_comando"] ?? null;
            $command = $command === null || $command === "" ? null : strtoupper(trim((string) $command));
            if (preg_match('/\A[A-Z0-9_]{1,80}\z/', $event) !== 1
                || ($command !== null && !in_array($command, self::COMANDOS, true))) {
                throw new RuntimeException("Configuração de gatilhos da Dala inválida.");
            }
            $triggers[$event] = [
                "acao_comando" => $command,
                "ativo" => !empty($item["ativo"]) && !in_array($event, self::GATILHOS_SEMPRE_INATIVOS, true) ? 1 : 0,
            ];
        }
        return $triggers;
    }

    private static function uuidV4(): string
    {
        if (function_exists("trace_uuid_v4")) {
            return \trace_uuid_v4();
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf("%s%s-%s-%s-%s-%s%s%s", str_split(bin2hex($bytes), 4));
    }
}
