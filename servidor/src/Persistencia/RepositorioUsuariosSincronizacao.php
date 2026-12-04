<?php

declare(strict_types=1);

namespace App\Persistencia;

use PDO;

/**
 * Logins da empresa entre o Central e os PCs industriais (1 PC = 1 Dala).
 *
 * PC → Central (eventos): USUARIO_CRIADO só cria conta nova; USUARIO_ATUALIZADO
 * e SENHA_ATUALIZADA só alteram conta ligada àquele PC, só nos campos que o PC
 * realmente mudou e só se o PC partiu da versão atual do Central (auth_version).
 * Nunca cria nem altera administrador (ADMIN_EMPRESA/ADMIN_DALLOGIX) e nunca toca
 * login de outra empresa.
 *
 * Central → PC (instantâneo): o PC recebe os logins da empresa (perfil, ativo,
 * hash, auth_version) e aplica, encerrando as sessões locais quando senha, perfil
 * ou ativo mudam.
 */
final class RepositorioUsuariosSincronizacao
{
    /** Perfis que um PC pode criar ou alterar no Central. */
    public const PERFIS_ACEITOS_DO_PC = ["SUPERVISOR", "USUARIO"];
    /** Perfis de empresa que o Central envia aos PCs. */
    public const PERFIS_EMPRESA = ["ADMIN_EMPRESA", "SUPERVISOR", "USUARIO"];
    private const HASH_BCRYPT = '/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/';

    public function __construct(private readonly PDO $connection)
    {
    }

    // ---------------------------------------------------------------- Central

    /**
     * Aplica no Central um evento de login vindo do PC.
     *
     * @return array{entity_id:int,resultado:string,mapping:array<string,mixed>|null}
     */
    public function aplicarEventoDoPc(
        int $companyId,
        int $installationId,
        string $action,
        array $data,
        int $localUserId,
        bool $replay,
    ): array {
        $email = strtolower(trim((string) ($data["email"] ?? "")));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            // PC antigo (payload sem e-mail/hash): aceito sem aplicar nada.
            return $this->resultado(0, "ignorado_payload_incompleto");
        }
        if ($action === "USUARIO_CRIADO") {
            return $this->aplicarCriado($companyId, $installationId, $email, $data, $localUserId, $replay);
        }
        return $this->aplicarAtualizado($companyId, $installationId, $action, $email, $data, $localUserId, $replay);
    }

    private function aplicarCriado(int $companyId, int $installationId, string $email, array $data, int $localUserId, bool $replay): array
    {
        $existing = $this->buscarCentralPorEmail($email);
        if ($existing !== null) {
            // Nunca altera conta existente. Se foi este mesmo PC que a criou
            // (reenvio), só devolve o vínculo para o PC gravar o id central.
            if ((int) ($existing["company_id"] ?? 0) === $companyId
                && (int) ($existing["source_installation_id"] ?? 0) === $installationId
                && $installationId > 0
            ) {
                return $this->resultado((int) $existing["id"], "ja_criado", $this->mapeamento($localUserId, $existing));
            }
            return $this->resultado(
                (int) ($existing["company_id"] ?? 0) === $companyId ? (int) $existing["id"] : 0,
                "conflito_email_existente",
            );
        }
        if ($replay) {
            return $this->resultado(0, "ignorado_reenvio");
        }
        $role = strtoupper(trim((string) ($data["role"] ?? "")));
        $hash = (string) ($data["password_hash"] ?? "");
        if (!in_array($role, self::PERFIS_ACEITOS_DO_PC, true)) {
            return $this->resultado(0, "recusado_perfil");
        }
        if (preg_match(self::HASH_BCRYPT, $hash) !== 1) {
            return $this->resultado(0, "ignorado_payload_incompleto");
        }
        $name = trim((string) ($data["name"] ?? ""));
        $this->connection->prepare(
            "INSERT INTO usuarios
                (company_id, source_installation_id, name, email, password_hash, role, active, must_change_password)
             VALUES (:company_id, :source_installation_id, :name, :email, :password_hash, :role, :active, :must_change)",
        )->execute([
            "company_id" => $companyId,
            "source_installation_id" => $installationId > 0 ? $installationId : null,
            "name" => mb_substr($name !== "" ? $name : $email, 0, 160),
            "email" => $email,
            "password_hash" => $hash,
            "role" => $role,
            "active" => $this->bool($data["active"] ?? true) ? 1 : 0,
            "must_change" => $this->bool($data["must_change_password"] ?? false) ? 1 : 0,
        ]);
        $created = $this->buscarCentralPorEmail($email);
        return $this->resultado((int) ($created["id"] ?? 0), "criado", $created ? $this->mapeamento($localUserId, $created) : null);
    }

    private function aplicarAtualizado(int $companyId, int $installationId, string $action, string $email, array $data, int $localUserId, bool $replay): array
    {
        $target = $this->buscarCentralPorEmail($email);
        if ($target === null || (int) ($target["company_id"] ?? 0) !== $companyId) {
            return $this->resultado(0, "ignorado_conta_inexistente");
        }
        $targetId = (int) $target["id"];
        $remoteUserId = filter_var($data["remote_user_id"] ?? null, FILTER_VALIDATE_INT);
        $linked = ($installationId > 0 && (int) ($target["source_installation_id"] ?? 0) === $installationId)
            || ($remoteUserId !== false && $remoteUserId !== null && (int) $remoteUserId === $targetId);
        if (!$linked) {
            return $this->resultado($targetId, "recusado_conta_nao_ligada_ao_pc");
        }
        if (!in_array((string) $target["role"], self::PERFIS_ACEITOS_DO_PC, true)) {
            return $this->resultado($targetId, "recusado_conta_administrativa");
        }
        if ($replay) {
            return $this->resultado($targetId, "ignorado_reenvio", $this->mapeamento($localUserId, $target));
        }
        $passwordReset = $action === "SENHA_ATUALIZADA" || ($data["password_reset"] ?? false) === true;
        $baseVersion = filter_var($data["base_auth_version"] ?? null, FILTER_VALIDATE_INT);
        if ($baseVersion === false || $baseVersion === null) {
            // PC antigo: não sabe de qual versão partiu. Durante a transição
            // (PC antigo com Central novo) aplica só a senha redefinida no PC,
            // como o Central antigo fazia; nome, perfil e ativo não sobrescrevem.
            return $passwordReset
                ? $this->aplicarSenhaSemVersao($companyId, $targetId, $email, $target, $data, $localUserId)
                : $this->resultado($targetId, "ignorado_sem_versao");
        }
        if ((int) $baseVersion !== (int) $target["auth_version"]) {
            return $this->resultado($targetId, "conflito_versao_antiga");
        }

        $sets = [];
        $params = ["id" => $targetId, "company_id" => $companyId];
        $credentialChanged = false;
        if ($action === "USUARIO_ATUALIZADO") {
            $name = trim((string) ($data["name"] ?? ""));
            if (($data["name_changed"] ?? false) === true && $name !== "" && mb_strlen($name) <= 160 && $name !== (string) $target["name"]) {
                $sets[] = "name = :name";
                $params["name"] = $name;
            }
            $role = strtoupper(trim((string) ($data["role"] ?? "")));
            if (($data["role_changed"] ?? false) === true && $role !== (string) $target["role"]) {
                if (!in_array($role, self::PERFIS_ACEITOS_DO_PC, true)) {
                    return $this->resultado($targetId, "recusado_perfil");
                }
                $sets[] = "role = :role";
                $params["role"] = $role;
                $credentialChanged = true;
            }
            if (($data["active_changed"] ?? false) === true) {
                $active = $this->bool($data["active"] ?? null) ? 1 : 0;
                if ($active !== (int) $target["active"]) {
                    $sets[] = "active = :active";
                    $params["active"] = $active;
                    $credentialChanged = true;
                }
            }
        }
        if ($passwordReset) {
            $hash = (string) ($data["password_hash"] ?? "");
            if (preg_match(self::HASH_BCRYPT, $hash) !== 1) {
                return $this->resultado($targetId, "ignorado_payload_incompleto");
            }
            if (!hash_equals((string) $target["password_hash"], $hash)) {
                $sets[] = "password_hash = :password_hash";
                $params["password_hash"] = $hash;
                $credentialChanged = true;
            }
            $sets[] = "must_change_password = :must_change";
            $params["must_change"] = $this->bool($data["must_change_password"] ?? false) ? 1 : 0;
        }
        if ($sets === []) {
            return $this->resultado($targetId, "sem_mudanca", $this->mapeamento($localUserId, $target));
        }
        if ($credentialChanged) {
            $sets[] = "auth_version = auth_version + 1";
        }
        $this->connection->prepare(
            "UPDATE usuarios SET " . implode(", ", $sets) . " WHERE id = :id AND company_id = :company_id",
        )->execute($params);
        $updated = $this->buscarCentralPorEmail($email) ?? $target;
        return $this->resultado($targetId, "atualizado", $this->mapeamento($localUserId, $updated));
    }

    /**
     * PC antigo (sem base_auth_version) com senha redefinida: aplica só
     * password_hash e must_change_password e incrementa auth_version.
     */
    private function aplicarSenhaSemVersao(int $companyId, int $targetId, string $email, array $target, array $data, int $localUserId): array
    {
        $hash = (string) ($data["password_hash"] ?? "");
        if (preg_match(self::HASH_BCRYPT, $hash) !== 1) {
            return $this->resultado($targetId, "ignorado_sem_versao");
        }
        if (hash_equals((string) $target["password_hash"], $hash)) {
            return $this->resultado($targetId, "sem_mudanca", $this->mapeamento($localUserId, $target));
        }
        $this->connection->prepare(
            "UPDATE usuarios SET password_hash = :password_hash, must_change_password = :must_change,
                 auth_version = auth_version + 1
             WHERE id = :id AND company_id = :company_id",
        )->execute([
            "password_hash" => $hash,
            "must_change" => $this->bool($data["must_change_password"] ?? false) ? 1 : 0,
            "id" => $targetId,
            "company_id" => $companyId,
        ]);
        $updated = $this->buscarCentralPorEmail($email) ?? $target;
        return $this->resultado($targetId, "senha_atualizada_sem_versao", $this->mapeamento($localUserId, $updated));
    }

    /** @return list<array<string,mixed>> */
    public function listarParaInstantaneo(int $companyId): array
    {
        $statement = $this->connection->prepare(
            "SELECT id, name, email, role, active, password_hash, must_change_password, auth_version
             FROM usuarios
             WHERE company_id = :company_id AND role IN ('ADMIN_EMPRESA', 'SUPERVISOR', 'USUARIO')
             ORDER BY id",
        );
        $statement->execute(["company_id" => $companyId]);
        return array_map(static fn (array $row): array => [
            "id" => (int) $row["id"],
            "name" => (string) $row["name"],
            "email" => strtolower((string) $row["email"]),
            "role" => (string) $row["role"],
            "active" => (int) $row["active"] === 1,
            // Conta inativa só precisa chegar desativada ao PC: o hash não vai.
            "password_hash" => (int) $row["active"] === 1 ? (string) $row["password_hash"] : null,
            "must_change_password" => (int) $row["must_change_password"] === 1,
            "auth_version" => (int) $row["auth_version"],
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    // --------------------------------------------------------------------- PC

    /**
     * Aplica no PC os logins da empresa enviados pelo Central. Login com evento
     * ainda não enviado mantém nome e senha locais (a mudança local vai primeiro
     * ao Central), mas desativação e redução de perfil feitas no Central valem
     * sempre. Conta inativa chega sem hash: só é desativada.
     */
    public function aplicarInstantaneo(int $companyId, array $remoteUsers): int
    {
        $updated = 0;
        foreach ($remoteUsers as $remote) {
            if (!is_array($remote)) {
                continue;
            }
            $remoteId = filter_var($remote["id"] ?? null, FILTER_VALIDATE_INT);
            $email = strtolower(trim((string) ($remote["email"] ?? "")));
            $role = strtoupper(trim((string) ($remote["role"] ?? "")));
            $hash = (string) ($remote["password_hash"] ?? "");
            $name = trim((string) ($remote["name"] ?? ""));
            $version = filter_var($remote["auth_version"] ?? null, FILTER_VALIDATE_INT);
            $active = $this->bool($remote["active"] ?? false) ? 1 : 0;
            $hasHash = preg_match(self::HASH_BCRYPT, $hash) === 1;
            if ($remoteId === false || $remoteId === null || $remoteId < 1
                || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || !in_array($role, self::PERFIS_EMPRESA, true)
                || (!$hasHash && $active === 1)
                || $version === false || $version === null
            ) {
                continue;
            }
            $name = mb_substr($name !== "" ? $name : $email, 0, 160);
            $mustChange = $this->bool($remote["must_change_password"] ?? false) ? 1 : 0;

            $byRemote = $this->buscarLocal("remote_user_id = :value", (int) $remoteId);
            $byEmail = $this->buscarLocal("email = :value", $email);
            if ($byRemote !== null && $byEmail !== null && (int) $byRemote["id"] !== (int) $byEmail["id"]) {
                continue;
            }
            $local = $byRemote ?? $byEmail;
            if ($local === null) {
                if ($active !== 1) {
                    continue;
                }
                $this->connection->prepare(
                    "INSERT INTO usuarios
                        (company_id, remote_user_id, name, email, password_hash, role, active, must_change_password, remote_auth_version)
                     VALUES (:company_id, :remote_user_id, :name, :email, :password_hash, :role, 1, :must_change, :remote_auth_version)",
                )->execute([
                    "company_id" => $companyId,
                    "remote_user_id" => (int) $remoteId,
                    "name" => $name,
                    "email" => $email,
                    "password_hash" => $hash,
                    "role" => $role,
                    "must_change" => $mustChange,
                    "remote_auth_version" => (int) $version,
                ]);
                $updated++;
                continue;
            }
            if ((int) ($local["company_id"] ?? 0) !== $companyId
                || ($local["remote_user_id"] !== null && (int) $local["remote_user_id"] !== (int) $remoteId)
                || (string) $local["email"] !== $email
            ) {
                continue;
            }
            if ($this->temEventoPendente((int) $local["id"]) || !$hasHash) {
                // Evento local na fila (ou conta inativa sem hash): só aplica a
                // perda de acesso decidida no Central.
                $updated += $this->aplicarPerdaDeAcesso($companyId, $local, $role, $active);
                continue;
            }
            $hashChanged = !hash_equals((string) $local["password_hash"], $hash);
            $accessChanged = (string) $local["role"] !== $role || (int) $local["active"] !== $active;
            $knownVersion = $local["remote_auth_version"] === null ? null : (int) $local["remote_auth_version"];
            $changed = $hashChanged || $accessChanged
                || $local["remote_user_id"] === null
                || (string) $local["name"] !== $name
                || (int) $local["must_change_password"] !== $mustChange
                || $knownVersion !== (int) $version;
            if (!$changed) {
                continue;
            }
            // Encerra as sessões locais quando o acesso muda ou quando a senha foi
            // trocada no Central. Na primeira sincronização (versão ainda
            // desconhecida) só o sal do hash difere: não derruba o operador.
            $endSessions = $accessChanged || ($hashChanged && $knownVersion !== null && $knownVersion !== (int) $version);
            $this->connection->prepare(
                "UPDATE usuarios
                 SET remote_user_id = :remote_user_id, name = :name, password_hash = :password_hash,
                     role = :role, active = :active, must_change_password = :must_change,
                     remote_auth_version = :remote_auth_version"
                    . ($endSessions ? ", auth_version = auth_version + 1" : "")
                    . " WHERE id = :id AND company_id = :company_id",
            )->execute([
                "remote_user_id" => (int) $remoteId,
                "name" => $name,
                "password_hash" => $hash,
                "role" => $role,
                "active" => $active,
                "must_change" => $mustChange,
                "remote_auth_version" => (int) $version,
                "id" => (int) $local["id"],
                "company_id" => $companyId,
            ]);
            $updated++;
        }
        return $updated;
    }

    /** Desativação e redução de perfil vindas do Central; nome e senha locais ficam. */
    private function aplicarPerdaDeAcesso(int $companyId, array $local, string $remoteRole, int $remoteActive): int
    {
        $rank = ["USUARIO" => 1, "SUPERVISOR" => 2, "ADMIN_EMPRESA" => 3];
        $sets = [];
        $params = ["id" => (int) $local["id"], "company_id" => $companyId];
        if ($remoteActive === 0 && (int) $local["active"] === 1) {
            $sets[] = "active = 0";
        }
        if (($rank[$remoteRole] ?? 0) > 0 && ($rank[$remoteRole] ?? 0) < ($rank[(string) $local["role"]] ?? 0)) {
            $sets[] = "role = :role";
            $params["role"] = $remoteRole;
        }
        if ($sets === []) {
            return 0;
        }
        $this->connection->prepare(
            "UPDATE usuarios SET " . implode(", ", $sets) . ", auth_version = auth_version + 1
             WHERE id = :id AND company_id = :company_id",
        )->execute($params);
        return 1;
    }

    /**
     * Logins criados no PC antes desta versão nunca foram ao Central. Envia uma
     * única vez (remote_auth_version passa a 1, versão inicial no Central).
     */
    public function reenviarCriadosSomenteNoPc(int $companyId): int
    {
        $statement = $this->connection->prepare(
            "SELECT id, role FROM usuarios
             WHERE company_id = :company_id AND remote_user_id IS NULL AND remote_auth_version IS NULL
               AND role IN ('SUPERVISOR', 'USUARIO')
             ORDER BY id",
        );
        $statement->execute(["company_id" => $companyId]);
        $sent = 0;
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $user) {
            if ($this->temEventoPendente((int) $user["id"])) {
                continue;
            }
            $this->connection->prepare(
                "INSERT INTO fila_sincronizacao (company_id, event_uuid, aggregate_type, aggregate_id, payload)
                 VALUES (:company_id, :event_uuid, 'user', :aggregate_id, :payload)",
            )->execute([
                "company_id" => $companyId,
                "event_uuid" => self::uuid(),
                "aggregate_id" => (int) $user["id"],
                "payload" => json_encode([
                    "action" => "USUARIO_CRIADO",
                    "entity_type" => "user",
                    "entity_id" => (int) $user["id"],
                    "data" => ["company_id" => $companyId, "role" => (string) $user["role"], "resync" => true],
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);
            $this->connection->prepare(
                "UPDATE usuarios SET remote_auth_version = 1 WHERE id = :id AND remote_auth_version IS NULL",
            )->execute(["id" => (int) $user["id"]]);
            $sent++;
        }
        return $sent;
    }

    /** Grava no PC o id central e a versão devolvidos pelo Central. */
    public function aplicarMapeamento(int $companyId, int $localUserId, int $remoteUserId, ?int $remoteAuthVersion): void
    {
        if ($localUserId <= 0 || $remoteUserId <= 0) {
            return;
        }
        $other = $this->connection->prepare("SELECT id FROM usuarios WHERE remote_user_id = :remote_id AND id <> :id LIMIT 1");
        $other->execute(["remote_id" => $remoteUserId, "id" => $localUserId]);
        if ($other->fetchColumn() !== false) {
            return;
        }
        $current = $this->connection->prepare(
            "SELECT remote_user_id, remote_auth_version FROM usuarios WHERE id = :id AND company_id = :company_id LIMIT 1",
        );
        $current->execute(["id" => $localUserId, "company_id" => $companyId]);
        $row = $current->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row["remote_user_id"] !== null && (int) $row["remote_user_id"] !== $remoteUserId)) {
            return;
        }
        // Edições ainda na fila já anteciparam a versão seguinte: nunca recua.
        $version = $row["remote_auth_version"] === null ? null : (int) $row["remote_auth_version"];
        if ($remoteAuthVersion !== null && ($version === null || $remoteAuthVersion > $version)) {
            $version = $remoteAuthVersion;
        }
        $this->connection->prepare(
            "UPDATE usuarios SET remote_user_id = :remote_id, remote_auth_version = :version
             WHERE id = :id AND company_id = :company_id",
        )->execute([
            "remote_id" => $remoteUserId,
            "version" => $version,
            "id" => $localUserId,
            "company_id" => $companyId,
        ]);
    }

    public function temEventoPendente(int $localUserId): bool
    {
        $statement = $this->connection->prepare(
            "SELECT 1 FROM fila_sincronizacao
             WHERE aggregate_type = 'user' AND aggregate_id = :id AND status <> 'ENVIADO' LIMIT 1",
        );
        $statement->execute(["id" => $localUserId]);
        return $statement->fetchColumn() !== false;
    }

    // ---------------------------------------------------------------- apoio

    /** @return array<string,mixed>|null */
    private function buscarCentralPorEmail(string $email): ?array
    {
        $lock = $this->connection->getAttribute(PDO::ATTR_DRIVER_NAME) === "sqlite" ? "" : " FOR UPDATE";
        $statement = $this->connection->prepare(
            "SELECT id, company_id, source_installation_id, name, role, active, password_hash, auth_version
             FROM usuarios WHERE email = :email LIMIT 1" . $lock,
        );
        $statement->execute(["email" => $email]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    private function buscarLocal(string $condition, int|string $value): ?array
    {
        $statement = $this->connection->prepare(
            "SELECT id, company_id, remote_user_id, name, email, password_hash, role, active,
                    must_change_password, remote_auth_version
             FROM usuarios WHERE {$condition} LIMIT 1",
        );
        $statement->execute(["value" => $value]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<string,mixed>|null */
    private function mapeamento(int $localUserId, array $central): ?array
    {
        if ($localUserId <= 0) {
            return null;
        }
        return [
            "local" => ["user_id" => $localUserId],
            "remote" => ["user_id" => (int) $central["id"], "auth_version" => (int) $central["auth_version"]],
        ];
    }

    /** @return array{entity_id:int,resultado:string,mapping:array<string,mixed>|null} */
    private function resultado(int $entityId, string $resultado, ?array $mapping = null): array
    {
        return ["entity_id" => $entityId, "resultado" => $resultado, "mapping" => $mapping];
    }

    private function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . "-" . substr($hex, 8, 4) . "-" . substr($hex, 12, 4) . "-"
            . substr($hex, 16, 4) . "-" . substr($hex, 20, 12);
    }
}
