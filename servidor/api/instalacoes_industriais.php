<?php

declare(strict_types=1);

require_once __DIR__ . "/../configuracao/bootstrap.php";
require_once __DIR__ . "/../src/Aplicacao/PoliticaGestaoPcIndustrial.php";

use App\Aplicacao\PoliticaGestaoPcIndustrial;

$actor = require_session_user();
$isMaster = ($actor["role"] ?? "") === "ADMIN_DALLOGIX";
$method = strtoupper((string) ($_SERVER["REQUEST_METHOD"] ?? "GET"));
if ($method === "GET") {
    session_write_close();
}
$pdo = db();

$resolveCompanyId = static function (mixed $raw, bool $master, array $user): int {
    if ($master) {
        $companyId = filter_var($raw, FILTER_VALIDATE_INT);
        if (!$companyId || (int) $companyId < 1) {
            json_response(["error" => "Empresa não informada."], 422);
        }
        return (int) $companyId;
    }
    $companyId = (int) ($user["company_id"] ?? 0);
    if ($companyId < 1) {
        json_response(["error" => "Usuário sem empresa vinculada."], 403);
    }
    if ($raw !== null && $raw !== "" && (int) $raw !== $companyId) {
        json_response(["error" => "Perfil sem permissão para consultar esta empresa."], 403);
    }
    return $companyId;
};

if ($method === "GET") {
    if (!$isMaster && !in_array(($actor["role"] ?? ""), ["ADMIN_EMPRESA", "SUPERVISOR"], true)) {
        json_response(["error" => "Somente o administrador e o supervisor da empresa podem consultar seus PCs industriais."], 403);
    }
    $rawCompanyId = $_GET["company_id"] ?? null;
    $companyId = $resolveCompanyId($rawCompanyId, $isMaster, $actor);
    // O administrador da empresa também precisa ver os PCs arquivados dela.
    $includeArchived = ($isMaster || ($actor["role"] ?? "") === "ADMIN_EMPRESA")
        && (($_GET["include_archived"] ?? "") === "1");
    $pagination = parametros_paginacao_lista($_GET);
    $equipmentPagination = parametros_paginacao_lista([
        "limit" => $_GET["equipment_limit"] ?? 100,
        "cursor" => $_GET["equipment_cursor"] ?? 0,
    ]);
    $pcSignalLimitSeconds = max(5, min(300, (int) (getenv("HEALTH_DEVICE_STALE_SECONDS") ?: 30)));
    $statement = $pdo->prepare(
        "SELECT p.id, p.company_id, p.equipment_id, p.name,
                CASE WHEN p.status = 'ONLINE' AND (p.last_seen_at IS NULL
                     OR p.last_seen_at < DATE_SUB(NOW(3), INTERVAL {$pcSignalLimitSeconds} SECOND))
                     THEN 'OFFLINE' ELSE p.status END AS status,
                p.last_seen_at,
                p.activated_at, (p.sync_token_hash IS NOT NULL) AS activated,
                p.access_blocked_at, p.archived_at,
                p.activation_code_preview, p.activation_code_created_at,
                p.activation_code_expires_at,
                (p.activation_code IS NOT NULL AND p.activation_code_used_at IS NULL
                  AND p.activation_code_expires_at > NOW()) AS activation_code_pending,
                CASE WHEN p.activation_code_used_at IS NULL AND p.activation_code_expires_at > NOW()
                       AND p.access_blocked_at IS NULL AND p.archived_at IS NULL
                     THEN p.activation_code ELSE NULL END AS activation_code,
                p.details AS pc_details, e.name AS equipment_name, e.equipment_code,
                CASE WHEN p.equipment_id IS NULL AND p.sync_token_hash IS NOT NULL
                     THEN p.last_equipment_code ELSE NULL END AS local_equipment_code
         FROM instalacoes_industriais p
         LEFT JOIN equipamentos e ON e.id = p.equipment_id AND e.company_id = p.company_id
         WHERE p.company_id = :company_id AND p.id > :cursor" . ($includeArchived ? "" : " AND p.archived_at IS NULL") . "
         ORDER BY p.id LIMIT :fetch_limit"
    );
    $statement->bindValue(":company_id", $companyId, PDO::PARAM_INT);
    $statement->bindValue(":cursor", $pagination["cursor"], PDO::PARAM_INT);
    $statement->bindValue(":fetch_limit", $pagination["limit"] + 1, PDO::PARAM_INT);
    $statement->execute();
    $installations = $statement->fetchAll(PDO::FETCH_ASSOC);
    $installationPage = pagina_lista_por_id($installations, $pagination["limit"]);
    $installations = $installationPage["data"];
    foreach ($installations as &$installation) {
        $installation["id"] = (int) $installation["id"];
        $installation["company_id"] = (int) $installation["company_id"];
        $installation["equipment_id"] = $installation["equipment_id"] === null
            ? null
            : (int) $installation["equipment_id"];
        $installation["activation_code_pending"] = (bool) $installation["activation_code_pending"];
        $installation["activated"] = (bool) $installation["activated"];
        $installation["access_blocked"] = $installation["access_blocked_at"] !== null;
        $installation["archived"] = $installation["archived_at"] !== null;
        $rawDetails = is_array($installation["pc_details"] ?? null)
            ? $installation["pc_details"]
            : json_decode((string) ($installation["pc_details"] ?? ""), true);
        $rawDisk = is_array($rawDetails) && is_array($rawDetails["disk"] ?? null)
            ? $rawDetails["disk"]
            : [];
        $freeBytes = filter_var($rawDisk["free_bytes"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 0]]);
        $totalBytes = filter_var($rawDisk["total_bytes"] ?? null, FILTER_VALIDATE_INT, ["options" => ["min_range" => 1]]);
        $freePercent = is_numeric($rawDisk["free_percent"] ?? null) ? (float) $rawDisk["free_percent"] : null;
        $installation["pc_details"] = ["disk" => []];
        if ($freeBytes !== false && $totalBytes !== false && $freeBytes <= $totalBytes && $freePercent !== null && $freePercent >= 0 && $freePercent <= 100) {
            $installation["pc_details"]["disk"] = [
                "free_bytes" => (int) $freeBytes,
                "total_bytes" => (int) $totalBytes,
                "free_percent" => round($freePercent, 2),
            ];
        }
        if (!$isMaster || !$installation["activation_code_pending"]) {
            $installation["activation_code"] = null;
        }
    }
    unset($installation);

    $equipmentStatement = $pdo->prepare(
        "SELECT e.id, e.name, e.equipment_code, p.id AS industrial_pc_id,
                p.name AS industrial_pc_name
         FROM equipamentos e
         LEFT JOIN instalacoes_industriais p ON p.equipment_id = e.id AND p.company_id = e.company_id
         WHERE e.company_id = :company_id AND e.id > :cursor
         ORDER BY e.id LIMIT :fetch_limit"
    );
    $equipmentStatement->bindValue(":company_id", $companyId, PDO::PARAM_INT);
    $equipmentStatement->bindValue(":cursor", $equipmentPagination["cursor"], PDO::PARAM_INT);
    $equipmentStatement->bindValue(":fetch_limit", $equipmentPagination["limit"] + 1, PDO::PARAM_INT);
    $equipmentStatement->execute();
    $equipmentOptions = array_map(static function (array $row): array {
        return [
            "id" => (int) $row["id"],
            "name" => (string) $row["name"],
            "equipment_code" => (string) $row["equipment_code"],
            "industrial_pc_id" => $row["industrial_pc_id"] === null
                ? null
                : (int) $row["industrial_pc_id"],
            "industrial_pc_name" => $row["industrial_pc_name"],
        ];
    }, $equipmentStatement->fetchAll(PDO::FETCH_ASSOC));
    $equipmentPage = pagina_lista_por_id($equipmentOptions, $equipmentPagination["limit"]);

    json_response(["data" => [
        "installations" => $installationPage["data"],
        "equipment_options" => $equipmentPage["data"],
    ], "pagination" => $installationPage["pagination"],
        "equipment_pagination" => $equipmentPage["pagination"],
    ]);
}

if ($method !== "POST") {
    json_response(["error" => "Método não permitido."], 405);
}
require_csrf();
$payload = request_json();
$action = strtolower(trim((string) ($payload["action"] ?? "")));
// Criar PC, código de ativação, revogação, arquivamento e exclusão são da
// Master; renomear, vincular/desvincular Dala e bloquear acesso também são do
// administrador da empresa, sempre limitado aos PCs da própria empresa.
if (!PoliticaGestaoPcIndustrial::podeExecutar((string) ($actor["role"] ?? ""), $action)) {
    json_response(["error" => "Somente o perfil Master pode executar esta ação em PCs industriais."], 403);
}
$actorCompanyId = $isMaster ? null : (int) ($actor["company_id"] ?? 0);
$requireInstallationCompany = static function (mixed $installationCompanyId) use ($isMaster, $actorCompanyId): void {
    if (!PoliticaGestaoPcIndustrial::empresaPermitida($isMaster, $actorCompanyId, (int) $installationCompanyId)) {
        throw new RuntimeException("PC industrial não encontrado.");
    }
};
$respondActionFailure = static function (
    Throwable $exception,
    string $logOrigin,
    string $fallback,
) use ($pdo): never {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($exception instanceof RuntimeException) {
        json_response(["error" => $exception->getMessage()], 409);
    }
    registrar_log_erro($exception, $logOrigin);
    json_response(["error" => $fallback], 500);
};

if ($action === "create") {
    $companyId = $resolveCompanyId($payload["company_id"] ?? null, true, $actor);
    $name = trim((string) ($payload["name"] ?? ""));
    $equipmentId = filter_var($payload["equipment_id"] ?? null, FILTER_VALIDATE_INT);
    if ($name === "" || mb_strlen($name) > 160) {
        json_response(["error" => "Informe um nome de até 160 caracteres para o PC industrial."], 422);
    }
    if (($payload["equipment_id"] ?? null) !== null && ($payload["equipment_id"] ?? "") !== "" && $equipmentId === false) {
        json_response(["error" => "Dala inválida."], 422);
    }
    $equipmentId = $equipmentId === false || $equipmentId === null ? null : (int) $equipmentId;
    $pdo->beginTransaction();
    try {
        $company = $pdo->prepare("SELECT id FROM empresas WHERE id = :id AND archived_at IS NULL LIMIT 1 FOR UPDATE");
        $company->execute(["id" => $companyId]);
        if (!$company->fetchColumn()) {
            throw new RuntimeException("Empresa não encontrada ou arquivada.");
        }
        if ($equipmentId !== null) {
            $equipment = $pdo->prepare(
                "SELECT id FROM equipamentos WHERE id = :id AND company_id = :company_id LIMIT 1 FOR UPDATE"
            );
            $equipment->execute(["id" => $equipmentId, "company_id" => $companyId]);
            if (!$equipment->fetchColumn()) {
                throw new RuntimeException("A Dala selecionada não pertence a esta empresa.");
            }
            $assigned = $pdo->prepare("SELECT id FROM instalacoes_industriais WHERE equipment_id = :equipment_id LIMIT 1");
            $assigned->execute(["equipment_id" => $equipmentId]);
            if ($assigned->fetchColumn()) {
                throw new RuntimeException("Esta Dala já está vinculada a outro PC industrial.");
            }
        }
        $insert = $pdo->prepare(
            "INSERT INTO instalacoes_industriais (company_id, equipment_id, name, created_by)
             VALUES (:company_id, :equipment_id, :name, :created_by)"
        );
        $insert->execute([
            "company_id" => $companyId,
            "equipment_id" => $equipmentId,
            "name" => $name,
            "created_by" => $actor["id"],
        ]);
        $installationId = (int) $pdo->lastInsertId();
        registrar_evento_operacional($pdo, $actor, "PC_INDUSTRIAL_CADASTRADO", "instalacao_industrial", $installationId, [
            "company_id" => $companyId,
            "equipment_id" => $equipmentId,
            "name" => $name,
        ]);
        $pdo->commit();
        json_response(["data" => ["id" => $installationId]], 201);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            json_response(["error" => "A Dala já está vinculada a outro PC industrial."], 409);
        }
        json_response(["error" => $exception->getMessage()], 409);
    }
}

if ($action === "assign_equipment") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    $equipmentId = filter_var($payload["equipment_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || ($payload["equipment_id"] ?? null) === "" || $equipmentId === false) {
        json_response(["error" => "Selecione uma Dala válida."], 422);
    }
    $installationId = (int) $installationId;
    $equipmentId = (int) $equipmentId;
    $pdo->beginTransaction();
    try {
        $installation = $pdo->prepare(
            "SELECT company_id, equipment_id, sync_token_hash, access_blocked_at, archived_at, last_equipment_code
             FROM instalacoes_industriais WHERE id = :id LIMIT 1 FOR UPDATE"
        );
        $installation->execute(["id" => $installationId]);
        $row = $installation->fetch();
        if (!$row) {
            throw new RuntimeException("PC industrial não encontrado.");
        }
        $requireInstallationCompany($row["company_id"]);
        if ($row["archived_at"] !== null || $row["access_blocked_at"] !== null) {
            throw new RuntimeException("Restaure e libere o acesso do PC industrial antes de vinculá-lo.");
        }
        if ($row["sync_token_hash"] !== null && $row["equipment_id"] !== null) {
            throw new RuntimeException("Este PC já foi ativado e está vinculado a uma Dala. Desvincule a Dala atual antes de escolher outra.");
        }
        $equipment = $pdo->prepare(
            "SELECT equipment_code FROM equipamentos WHERE id = :id AND company_id = :company_id LIMIT 1 FOR UPDATE"
        );
        $equipment->execute(["id" => $equipmentId, "company_id" => $row["company_id"]]);
        $equipmentCode = $equipment->fetchColumn();
        if ($equipmentCode === false) {
            throw new RuntimeException("A Dala selecionada não pertence a esta empresa.");
        }
        // PC ativado com Dala local só volta para a Dala de mesmo identificador.
        $refusal = PoliticaGestaoPcIndustrial::motivoRecusaVinculoDala(
            $row["sync_token_hash"] !== null,
            $row["last_equipment_code"] === null ? null : (string) $row["last_equipment_code"],
            (string) $equipmentCode,
        );
        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }
        $assigned = $pdo->prepare(
            "SELECT id FROM instalacoes_industriais WHERE equipment_id = :equipment_id AND id <> :id LIMIT 1"
        );
        $assigned->execute(["equipment_id" => $equipmentId, "id" => $installationId]);
        if ($assigned->fetchColumn()) {
            throw new RuntimeException("Esta Dala já está vinculada a outro PC industrial.");
        }
        $update = $pdo->prepare(
            "UPDATE instalacoes_industriais SET equipment_id = :equipment_id, auto_link_first_dala = 0,
                 last_equipment_code = NULL
             WHERE id = :id AND company_id = :company_id"
        );
        $update->execute([
            "equipment_id" => $equipmentId,
            "id" => $installationId,
            "company_id" => $row["company_id"],
        ]);
        registrar_evento_operacional($pdo, $actor, "PC_INDUSTRIAL_DALA_VINCULADA", "instalacao_industrial", $installationId, [
            "company_id" => (int) $row["company_id"],
            "equipment_id" => $equipmentId,
        ]);
        $pdo->commit();
        json_response(["data" => ["id" => $installationId, "equipment_id" => $equipmentId]]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
            json_response(["error" => "Esta Dala já está vinculada a outro PC industrial."], 409);
        }
        json_response(["error" => $exception->getMessage()], 409);
    }
}

if ($action === "unassign_equipment") {
    // Libera a Dala de um PC (troca de PC após manutenção, PC substituído).
    // O PC volta a poder vincular a primeira Dala que cadastrar e pode ser
    // vinculado de novo pelo administrador a qualquer momento.
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || (int) $installationId < 1) {
        json_response(["error" => "PC industrial não informado."], 422);
    }
    $installationId = (int) $installationId;
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "SELECT p.company_id, p.equipment_id, p.name, p.sync_token_hash, e.equipment_code
             FROM instalacoes_industriais p
             LEFT JOIN equipamentos e ON e.id = p.equipment_id AND e.company_id = p.company_id
             WHERE p.id = :id LIMIT 1 FOR UPDATE"
        );
        $statement->execute(["id" => $installationId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new RuntimeException("PC industrial não encontrado.");
        }
        $requireInstallationCompany($row["company_id"]);
        if ($row["equipment_id"] === null) {
            $pdo->commit();
            json_response(["data" => ["id" => $installationId, "equipment_id" => null]]);
        }
        $activeLoading = $pdo->prepare(
            "SELECT 1 FROM carregamentos
             WHERE company_id = :company_id AND equipment_id = :equipment_id
               AND state IN ('CARREGANDO', 'PAUSADO', 'FINALIZANDO', 'EMERGENCIA')
             LIMIT 1"
        );
        $activeLoading->execute([
            "company_id" => (int) $row["company_id"],
            "equipment_id" => (int) $row["equipment_id"],
        ]);
        if ($activeLoading->fetchColumn() !== false) {
            throw new RuntimeException("Não é possível desvincular o PC enquanto a Dala estiver operando um carregamento.");
        }
        // O PC ativado continua com a Dala na base local: guarde o identificador
        // para que o próximo vínculo não o ligue a uma Dala de outro código.
        $pdo->prepare(
            "UPDATE instalacoes_industriais SET equipment_id = NULL, auto_link_first_dala = 1,
                 last_equipment_code = :last_equipment_code
             WHERE id = :id AND company_id = :company_id"
        )->execute([
            "id" => $installationId,
            "company_id" => (int) $row["company_id"],
            "last_equipment_code" => $row["sync_token_hash"] !== null && $row["equipment_code"] !== null
                ? (string) $row["equipment_code"]
                : null,
        ]);
        registrar_evento_operacional($pdo, $actor, "PC_INDUSTRIAL_DALA_DESVINCULADA", "instalacao_industrial", $installationId, [
            "company_id" => (int) $row["company_id"],
            "previous_equipment_id" => (int) $row["equipment_id"],
            "name" => (string) $row["name"],
        ]);
        $pdo->commit();
        json_response(["data" => ["id" => $installationId, "equipment_id" => null]]);
    } catch (Throwable $exception) {
        $respondActionFailure(
            $exception,
            "pc_industrial_desvinculo_dala",
            "Não foi possível desvincular a Dala do PC industrial. Consulte os logs do sistema.",
        );
    }
}

if ($action === "block_access" || $action === "unblock_access") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || (int) $installationId < 1) {
        json_response(["error" => "PC industrial não informado."], 422);
    }
    $installationId = (int) $installationId;
    $blocked = $action === "block_access";
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "SELECT company_id, equipment_id, name, access_blocked_at, archived_at
             FROM instalacoes_industriais WHERE id = :id LIMIT 1 FOR UPDATE"
        );
        $statement->execute(["id" => $installationId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new RuntimeException("PC industrial não encontrado.");
        }
        $requireInstallationCompany($row["company_id"]);
        if ($row["archived_at"] !== null) {
            throw new RuntimeException("Restaure o PC industrial antes de alterar o acesso.");
        }
        $alreadyBlocked = $row["access_blocked_at"] !== null;
        if ($alreadyBlocked === $blocked) {
            $pdo->commit();
            json_response(["data" => ["id" => $installationId, "blocked" => $blocked]]);
        }
        $update = $pdo->prepare(
            "UPDATE instalacoes_industriais
             SET access_blocked_at = " . ($blocked ? "NOW(3)" : "NULL") . ",
                 status = 'DESCONHECIDO', last_seen_at = NULL, details = NULL
             WHERE id = :id AND company_id = :company_id AND archived_at IS NULL"
        );
        $update->execute([
            "id" => $installationId,
            "company_id" => (int) $row["company_id"],
        ]);
        registrar_evento_operacional(
            $pdo,
            $actor,
            $blocked ? "ACESSO_PC_INDUSTRIAL_BLOQUEADO" : "ACESSO_PC_INDUSTRIAL_LIBERADO",
            "instalacao_industrial",
            $installationId,
            [
                "company_id" => (int) $row["company_id"],
                "equipment_id" => $row["equipment_id"] === null ? null : (int) $row["equipment_id"],
                "name" => (string) $row["name"],
            ],
        );
        $pdo->commit();
        json_response(["data" => ["id" => $installationId, "blocked" => $blocked]]);
    } catch (Throwable $exception) {
        $respondActionFailure(
            $exception,
            "pc_industrial_bloqueio_acesso",
            "Não foi possível alterar o acesso do PC industrial. Consulte os logs do sistema.",
        );
    }
}

if ($action === "archive" || $action === "restore_archive") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || (int) $installationId < 1) {
        json_response(["error" => "PC industrial não informado."], 422);
    }
    $installationId = (int) $installationId;
    $archive = $action === "archive";
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "SELECT company_id, equipment_id, name, archived_at
             FROM instalacoes_industriais WHERE id = :id LIMIT 1 FOR UPDATE"
        );
        $statement->execute(["id" => $installationId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new RuntimeException("PC industrial não encontrado.");
        }
        $currentlyArchived = $row["archived_at"] !== null;
        if ($currentlyArchived === $archive) {
            $pdo->commit();
            json_response(["data" => ["id" => $installationId, "archived" => $archive]]);
        }
        if ($archive) {
            $update = $pdo->prepare(
                "UPDATE instalacoes_industriais
                 SET archived_at = NOW(3), access_blocked_at = NOW(3),
                     sync_token_hash = NULL, activated_at = NULL,
                     activation_code = NULL, activation_code_hash = NULL,
                     activation_code_preview = NULL, activation_code_created_at = NULL,
                     activation_code_expires_at = NULL, activation_code_used_at = NULL,
                     status = 'DESCONHECIDO', last_seen_at = NULL, details = NULL
                 WHERE id = :id AND company_id = :company_id AND archived_at IS NULL"
            );
        } else {
            $update = $pdo->prepare(
                "UPDATE instalacoes_industriais
                 SET archived_at = NULL, access_blocked_at = NULL,
                     status = 'DESCONHECIDO', last_seen_at = NULL, details = NULL
                 WHERE id = :id AND company_id = :company_id AND archived_at IS NOT NULL"
            );
        }
        $update->execute([
            "id" => $installationId,
            "company_id" => (int) $row["company_id"],
        ]);
        registrar_evento_operacional(
            $pdo,
            $actor,
            $archive ? "PC_INDUSTRIAL_ARQUIVADO" : "PC_INDUSTRIAL_RESTAURADO",
            "instalacao_industrial",
            $installationId,
            [
                "company_id" => (int) $row["company_id"],
                "equipment_id" => $row["equipment_id"] === null ? null : (int) $row["equipment_id"],
                "name" => (string) $row["name"],
            ],
        );
        $pdo->commit();
        json_response(["data" => ["id" => $installationId, "archived" => $archive]]);
    } catch (Throwable $exception) {
        $respondActionFailure(
            $exception,
            "pc_industrial_arquivamento",
            "Não foi possível arquivar ou restaurar o PC industrial. Consulte os logs do sistema.",
        );
    }
}

if ($action === "delete_archived") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || (int) $installationId < 1) {
        json_response(["error" => "PC industrial não informado."], 422);
    }
    $installationId = (int) $installationId;
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "SELECT company_id, equipment_id, name, archived_at
             FROM instalacoes_industriais WHERE id = :id LIMIT 1 FOR UPDATE"
        );
        $statement->execute(["id" => $installationId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new RuntimeException("PC industrial não encontrado.");
        }
        if ($row["archived_at"] === null) {
            throw new RuntimeException("Arquive o PC industrial antes de excluí-lo.");
        }
        registrar_evento_operacional(
            $pdo,
            $actor,
            "PC_INDUSTRIAL_EXCLUIDO",
            "instalacao_industrial",
            $installationId,
            [
                "company_id" => (int) $row["company_id"],
                "equipment_id" => $row["equipment_id"] === null ? null : (int) $row["equipment_id"],
                "name" => (string) $row["name"],
            ],
        );
        $clearRomaneioAssignments = $pdo->prepare(
            "UPDATE romaneios
             SET assigned_installation_id = NULL, assigned_installation_company_id = NULL
             WHERE assigned_installation_id = :installation_id
               AND assigned_installation_company_id = :company_id"
        );
        $clearRomaneioAssignments->execute([
            "installation_id" => $installationId,
            "company_id" => (int) $row["company_id"],
        ]);
        $delete = $pdo->prepare(
            "DELETE FROM instalacoes_industriais
             WHERE id = :id AND company_id = :company_id AND archived_at IS NOT NULL"
        );
        $delete->execute([
            "id" => $installationId,
            "company_id" => (int) $row["company_id"],
        ]);
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException("Não foi possível excluir o PC industrial arquivado.");
        }
        $pdo->commit();
        json_response(["data" => ["id" => $installationId, "deleted" => true]]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_response(["error" => $exception->getMessage()], 409);
    }
}

if ($action === "revoke_access") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || (int) $installationId < 1) {
        json_response(["error" => "PC industrial não informado."], 422);
    }
    $installationId = (int) $installationId;
    $pdo->beginTransaction();
    try {
        $installation = $pdo->prepare(
            "SELECT company_id, equipment_id, sync_token_hash,
                    (activation_code_hash IS NOT NULL AND activation_code_used_at IS NULL
                      AND activation_code_expires_at > NOW()) AS activation_code_pending
             FROM instalacoes_industriais WHERE id = :id LIMIT 1 FOR UPDATE",
        );
        $installation->execute(["id" => $installationId]);
        $row = $installation->fetch();
        if (!$row) {
            throw new RuntimeException("PC industrial não encontrado.");
        }
        $revokingActiveAccess = $row["sync_token_hash"] !== null;
        if (!$revokingActiveAccess && !(bool) $row["activation_code_pending"]) {
            throw new RuntimeException("Este PC industrial já está sem acesso ativo.");
        }
        $revoke = $pdo->prepare(
            "UPDATE instalacoes_industriais
             SET sync_token_hash = NULL, activated_at = NULL,
                 activation_code = NULL, activation_code_hash = NULL,
                 activation_code_preview = NULL, activation_code_created_at = NULL,
                 activation_code_expires_at = NULL, activation_code_used_at = NULL,
                 status = 'DESCONHECIDO', last_seen_at = NULL, details = NULL
             WHERE id = :id AND company_id = :company_id",
        );
        $revoke->execute([
            "id" => $installationId,
            "company_id" => (int) $row["company_id"],
        ]);
        registrar_evento_operacional(
            $pdo,
            $actor,
            $revokingActiveAccess ? "ACESSO_PC_INDUSTRIAL_REVOGADO" : "CODIGO_PC_INDUSTRIAL_CANCELADO",
            "instalacao_industrial",
            $installationId,
            [
            "company_id" => (int) $row["company_id"],
            "equipment_id" => $row["equipment_id"] === null ? null : (int) $row["equipment_id"],
            ],
        );
        $markDelivered = $pdo->prepare(
            "UPDATE fila_sincronizacao q
             JOIN (
               SELECT company_id, MIN(last_delivered_queue_id) AS acknowledged_through
               FROM instalacoes_industriais
               WHERE company_id = :installation_company_id
                 AND sync_token_hash IS NOT NULL AND equipment_id IS NOT NULL
               GROUP BY company_id
             ) acknowledged ON acknowledged.company_id = q.company_id
               AND q.id <= acknowledged.acknowledged_through
             SET q.status = 'ENVIADO', q.last_error = NULL, q.processing_started_at = NULL
             WHERE q.company_id = :queue_company_id
               AND q.status IN ('PENDENTE', 'ERRO')",
        );
        $markDelivered->execute([
            "installation_company_id" => (int) $row["company_id"],
            "queue_company_id" => (int) $row["company_id"],
        ]);
        $pdo->commit();
        json_response(["data" => [
            "id" => $installationId,
            "revoked" => $revokingActiveAccess,
            "code_cancelled" => !$revokingActiveAccess,
        ]]);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_response(["error" => $exception->getMessage()], 409);
    }
}

if ($action === "generate_activation_code") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$installationId || (int) $installationId < 1) {
        json_response(["error" => "PC industrial não informado."], 422);
    }
    $installationId = (int) $installationId;
    $pdo->beginTransaction();
    try {
        $statement = $pdo->prepare(
            "SELECT p.id, p.company_id, p.equipment_id, p.name, p.sync_token_hash,
                    p.access_blocked_at, p.archived_at AS installation_archived_at,
                    p.activation_code, p.activation_code_used_at,
                    (p.activation_code_expires_at IS NOT NULL AND p.activation_code_expires_at > NOW()) AS code_unexpired,
                    c.name AS company_name, c.login_domain, c.archived_at AS company_archived_at,
                    (SELECT l.status FROM licencas l WHERE l.company_id = c.id ORDER BY l.id DESC LIMIT 1) AS license_status
             FROM instalacoes_industriais p
             JOIN empresas c ON c.id = p.company_id
             WHERE p.id = :id LIMIT 1 FOR UPDATE"
        );
        $statement->execute(["id" => $installationId]);
        $row = $statement->fetch();
        if (!$row || $row["company_archived_at"] !== null || $row["installation_archived_at"] !== null) {
            throw new RuntimeException("Empresa ou PC industrial não encontrado ou arquivado.");
        }
        if ($row["access_blocked_at"] !== null) {
            throw new RuntimeException("Desbloqueie o acesso antes de gerar o código do PC.");
        }
        if (($row["license_status"] ?? "") !== "ATIVA") {
            throw new RuntimeException("Ative a licença da empresa antes de gerar o código do PC.");
        }
        if ($row["sync_token_hash"] !== null) {
            throw new RuntimeException("Este PC já está ativado. Gere um novo acesso somente após revogar o PC atual.");
        }
        $pending = trim((string) ($row["activation_code"] ?? "")) !== ""
            && empty($row["activation_code_used_at"])
            && (bool) $row["code_unexpired"];
        if ($pending) {
            $pdo->commit();
            json_response(["data" => [
                "id" => $installationId,
                "name" => $row["name"],
                "company_name" => $row["company_name"],
                "login_domain" => $row["login_domain"],
                "activation_code" => $row["activation_code"],
            ]]);
        }
        $activation = gerar_codigo_ativacao_empresa();
        $update = $pdo->prepare(
            "UPDATE instalacoes_industriais
             SET activation_code = :code, activation_code_hash = :code_hash,
                 activation_code_preview = :preview, activation_code_created_at = NOW(),
                 activation_code_expires_at = DATE_ADD(NOW(), INTERVAL 7 DAY),
                 activation_code_used_at = NULL
             WHERE id = :id AND sync_token_hash IS NULL"
        );
        $update->execute([
            "code" => $activation["code"],
            "code_hash" => $activation["hash"],
            "preview" => $activation["preview"],
            "id" => $installationId,
        ]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException("Não foi possível liberar este PC industrial para ativação.");
        }
        registrar_evento_operacional($pdo, $actor, "CODIGO_PC_INDUSTRIAL_GERADO", "instalacao_industrial", $installationId, [
            "company_id" => (int) $row["company_id"],
            "equipment_id" => (int) $row["equipment_id"],
        ]);
        $pdo->commit();
        json_response(["data" => [
            "id" => $installationId,
            "name" => $row["name"],
            "company_name" => $row["company_name"],
            "login_domain" => $row["login_domain"],
            "activation_code" => $activation["code"],
        ]], 201);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_response(["error" => $exception->getMessage()], 409);
    }
}

if ($action === "rename") {
    $installationId = filter_var($payload["installation_id"] ?? null, FILTER_VALIDATE_INT);
    $name = trim((string) ($payload["name"] ?? ""));
    if (!$installationId || $name === "" || mb_strlen($name) > 160) {
        json_response(["error" => "Informe o PC industrial e um nome de até 160 caracteres."], 422);
    }
    $update = $pdo->prepare(
        "UPDATE instalacoes_industriais SET name = :name
         WHERE id = :id AND (:any_company = 1 OR company_id = :company_id)"
    );
    $update->execute([
        "name" => $name,
        "id" => (int) $installationId,
        "any_company" => $isMaster ? 1 : 0,
        "company_id" => (int) ($actorCompanyId ?? 0),
    ]);
    if ($update->rowCount() !== 1) {
        json_response(["error" => "PC industrial não encontrado ou nome sem alterações."], 404);
    }
    registrar_evento_operacional($pdo, $actor, "PC_INDUSTRIAL_RENOMEADO", "instalacao_industrial", (int) $installationId, ["name" => $name]);
    json_response(["data" => ["id" => (int) $installationId, "name" => $name]]);
}

json_response(["error" => "Ação de PC industrial inválida."], 422);
