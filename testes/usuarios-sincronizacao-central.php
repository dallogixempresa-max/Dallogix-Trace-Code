<?php
declare(strict_types=1);

// Logins vindos do PC no Central (achados de usuários): SUPERVISOR chega ao
// Central; USUARIO_CRIADO nunca altera conta existente; USUARIO_ATUALIZADO e
// SENHA_ATUALIZADA só valem para conta ligada ao PC, só nos campos alterados e
// a partir da versão atual; auth_version sobe quando senha/perfil/ativo mudam;
// nunca administrador nem outra empresa; payload de PC antigo não quebra.

require_once __DIR__ . '/../servidor/src/Persistencia/RepositorioUsuariosSincronizacao.php';

use App\Persistencia\RepositorioUsuariosSincronizacao;

$falhas = 0;
function confere(bool $ok, string $mensagem): void
{
    global $falhas;
    if (!$ok) {
        $falhas++;
        fwrite(STDERR, "FALHOU: $mensagem\n");
    }
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec("CREATE TABLE usuarios (
    id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NULL, remote_user_id INTEGER NULL UNIQUE,
    source_installation_id INTEGER NULL, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL, role TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1,
    must_change_password INTEGER NOT NULL DEFAULT 0, auth_version INTEGER NOT NULL DEFAULT 1,
    remote_auth_version INTEGER NULL)");

$hash = static fn(string $senha): string => password_hash($senha, PASSWORD_BCRYPT, ['cost' => 4]);
$p1 = $hash('senha-p1');
$p2 = $hash('senha-p2');
$p3 = $hash('senha-p3');
$insert = $db->prepare('INSERT INTO usuarios (id, company_id, source_installation_id, name, email, password_hash, role, active, auth_version)
    VALUES (:id, :company_id, :source, :name, :email, :hash, :role, :active, :version)');
$cria = static function (int $id, ?int $empresa, ?int $origem, string $email, string $hash, string $perfil, int $ativo = 1, int $versao = 1) use ($insert): void {
    $insert->execute(['id' => $id, 'company_id' => $empresa, 'source' => $origem, 'name' => $email, 'email' => $email,
        'hash' => $hash, 'role' => $perfil, 'active' => $ativo, 'version' => $versao]);
};
$cria(1, 9, null, 'dono@empresa.com.br', $p2, 'ADMIN_EMPRESA');
$cria(2, 9, null, 'joao@empresa.com.br', $p2, 'USUARIO', 0, 5);     // desativado no Central, senha P2
$cria(3, 7, null, 'outro@outra.com.br', $p1, 'USUARIO');
$cria(4, null, null, 'master@dallogix.com.br', $p1, 'ADMIN_DALLOGIX');
$cria(5, 9, 77, 'ana@empresa.com.br', $p1, 'USUARIO', 1, 3);        // criada pelo PC 77

$repo = new RepositorioUsuariosSincronizacao($db);
$linha = static function (int $id) use ($db): array {
    $s = $db->prepare('SELECT * FROM usuarios WHERE id = :id');
    $s->execute(['id' => $id]);
    return $s->fetch();
};
$porEmail = static function (string $email) use ($db): ?array {
    $s = $db->prepare('SELECT * FROM usuarios WHERE email = :email');
    $s->execute(['email' => $email]);
    return $s->fetch() ?: null;
};

// 1. SUPERVISOR criado no PC chega ao Central, ligado ao PC, com vínculo de volta.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', [
    'email' => 'maria@empresa.com.br', 'name' => 'Maria', 'role' => 'SUPERVISOR', 'active' => true,
    'password_hash' => $p1, 'must_change_password' => false,
], 41, false);
$maria = $porEmail('maria@empresa.com.br');
confere($maria !== null && $maria['role'] === 'SUPERVISOR' && (int) $maria['source_installation_id'] === 77, 'SUPERVISOR criado no PC existe no Central ligado ao PC.');
confere(($r['mapping']['local']['user_id'] ?? 0) === 41 && ($r['mapping']['remote']['user_id'] ?? 0) === (int) ($maria['id'] ?? -1)
    && ($r['mapping']['remote']['auth_version'] ?? 0) === 1, 'O Central devolve o id central para o PC gravar remote_user_id.');

// 2. Reenvio do mesmo USUARIO_CRIADO: devolve o vínculo, não altera nada.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', [
    'email' => 'maria@empresa.com.br', 'name' => 'Outra', 'role' => 'USUARIO', 'password_hash' => $p3,
], 41, true);
$maria2 = $porEmail('maria@empresa.com.br');
confere($maria2['name'] === 'Maria' && $maria2['role'] === 'SUPERVISOR' && $maria2['password_hash'] === $p1, 'Reenvio de criação não altera a conta.');
confere(($r['mapping']['remote']['user_id'] ?? 0) === (int) $maria2['id'], 'Reenvio devolve o vínculo.');

// 3. Nunca ADMIN_EMPRESA/ADMIN_DALLOGIX vindo do PC.
foreach (['ADMIN_EMPRESA', 'ADMIN_DALLOGIX'] as $perfil) {
    $r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', [
        'email' => strtolower($perfil) . '@empresa.com.br', 'name' => 'X', 'role' => $perfil, 'password_hash' => $p1,
    ], 42, false);
    confere($porEmail(strtolower($perfil) . '@empresa.com.br') === null && $r['resultado'] === 'recusado_perfil', "PC não cria $perfil no Central.");
}

// 4. USUARIO_CRIADO com e-mail já existente: conflito, conta intocada (sem tomada de conta).
$antes = $linha(1);
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', [
    'email' => 'dono@empresa.com.br', 'name' => 'Falso', 'role' => 'USUARIO', 'active' => true, 'password_hash' => $p3,
], 43, false);
confere($linha(1) == $antes && $r['resultado'] === 'conflito_email_existente' && $r['mapping'] === null, 'Criação com e-mail do dono não altera senha nem perfil do dono.');
$antes = $linha(3);
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', ['email' => 'outro@outra.com.br', 'role' => 'USUARIO', 'password_hash' => $p3], 44, false);
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', ['email' => 'master@dallogix.com.br', 'role' => 'USUARIO', 'password_hash' => $p3], 45, false);
confere($linha(3) == $antes && $linha(4)['password_hash'] === $p1, 'Login de outra empresa e Master ficam intocados.');

// 5. Conta não ligada ao PC (criada no Central, PC sem o id central): recusada.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'joao@empresa.com.br', 'name' => 'João', 'name_changed' => true, 'base_auth_version' => 5,
], 46, false);
confere($r['resultado'] === 'recusado_conta_nao_ligada_ao_pc' && $linha(2)['name'] === 'joao@empresa.com.br', 'Edição de conta não ligada ao PC é recusada.');

// 6. PC com cache velho (versão 4) edita só o nome de João: Central recusa; continua inativo e com P2.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'joao@empresa.com.br', 'remote_user_id' => 2, 'name' => 'João', 'role' => 'USUARIO', 'active' => 1,
    'name_changed' => true, 'role_changed' => false, 'active_changed' => false, 'password_reset' => false,
    'base_auth_version' => 4,
], 46, false);
$joao = $linha(2);
confere($r['resultado'] === 'conflito_versao_antiga' && (int) $joao['active'] === 0 && $joao['password_hash'] === $p2
    && $joao['name'] === 'joao@empresa.com.br', 'Estado velho do PC não reativa nem volta a senha no Central.');

// 7. Mesma edição a partir da versão atual: só o nome muda; desativação e senha preservadas.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'joao@empresa.com.br', 'remote_user_id' => 2, 'name' => 'João', 'role' => 'USUARIO', 'active' => 1,
    'name_changed' => true, 'role_changed' => false, 'active_changed' => false, 'password_reset' => false,
    'password_hash' => $p1, 'base_auth_version' => 5,
], 46, false);
$joao = $linha(2);
confere($joao['name'] === 'João' && (int) $joao['active'] === 0 && $joao['password_hash'] === $p2 && (int) $joao['auth_version'] === 5,
    'Edição só do nome não reativa, não troca senha e não mexe em auth_version.');
confere(($r['mapping']['remote']['auth_version'] ?? 0) === 5, 'Vínculo devolve a versão atual.');

// 8. Reativação explícita a partir da versão atual: aplica e incrementa auth_version.
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'joao@empresa.com.br', 'remote_user_id' => 2, 'name' => 'João', 'role' => 'USUARIO', 'active' => 1,
    'name_changed' => false, 'role_changed' => false, 'active_changed' => true, 'base_auth_version' => 5,
], 46, false);
$joao = $linha(2);
confere((int) $joao['active'] === 1 && (int) $joao['auth_version'] === 6, 'Ativar explicitamente no PC vale no Central e encerra sessões (auth_version+1).');

// 9. Redefinição de senha no PC: troca o hash e derruba as sessões do Central.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'ana@empresa.com.br', 'name' => 'ana@empresa.com.br', 'role' => 'USUARIO', 'active' => 1,
    'password_reset' => true, 'password_hash' => $p3, 'must_change_password' => false, 'base_auth_version' => 3,
], 47, false);
$ana = $linha(5);
confere($ana['password_hash'] === $p3 && (int) $ana['auth_version'] === 4, 'Senha redefinida no PC vale no Central com auth_version+1.');
confere(($r['mapping']['remote']['auth_version'] ?? 0) === 4, 'O PC recebe a nova versão.');

// 10. Duas edições em fila: a segunda parte da versão antecipada pelo PC.
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'ana@empresa.com.br', 'role' => 'SUPERVISOR', 'role_changed' => true, 'base_auth_version' => 4,
], 47, false);
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'ana@empresa.com.br', 'active' => 0, 'active_changed' => true, 'base_auth_version' => 5,
], 47, false);
$ana = $linha(5);
confere($ana['role'] === 'SUPERVISOR' && (int) $ana['active'] === 0 && (int) $ana['auth_version'] === 6, 'Promoção a SUPERVISOR e desativação feitas no PC chegam ao Central.');

// 11. Promoção a administrador vinda do PC é recusada; conta administrativa nunca é alterada pelo PC.
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'ana@empresa.com.br', 'role' => 'ADMIN_EMPRESA', 'role_changed' => true, 'base_auth_version' => 6,
], 47, false);
confere($linha(5)['role'] === 'SUPERVISOR' && (int) $linha(5)['auth_version'] === 6, 'PC não promove a ADMIN_EMPRESA.');
$antes = $linha(1);
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'dono@empresa.com.br', 'remote_user_id' => 1, 'password_reset' => true, 'password_hash' => $p3, 'base_auth_version' => 1,
], 48, false);
confere($linha(1) == $antes && $r['resultado'] === 'recusado_conta_administrativa', 'PC não altera conta ADMIN_EMPRESA no Central.');

// 12. SENHA_ATUALIZADA (troca da própria senha no PC) chega ao Central com as mesmas salvaguardas.
$r = $repo->aplicarEventoDoPc(9, 77, 'SENHA_ATUALIZADA', [
    'email' => 'maria@empresa.com.br', 'remote_user_id' => (int) $maria['id'], 'password_hash' => $p2,
    'must_change_password' => false, 'base_auth_version' => 1, 'forced_change' => true,
], 41, false);
$maria = $porEmail('maria@empresa.com.br');
confere($maria['password_hash'] === $p2 && (int) $maria['auth_version'] === 2, 'Troca da própria senha no PC vale no Central.');
$repo->aplicarEventoDoPc(9, 77, 'SENHA_ATUALIZADA', [
    'email' => 'maria@empresa.com.br', 'remote_user_id' => (int) $maria['id'], 'password_hash' => $p1, 'base_auth_version' => 1,
], 41, false);
confere($porEmail('maria@empresa.com.br')['password_hash'] === $p2, 'Troca de senha a partir de versão velha é recusada.');

// 13. Reenvio de edição já aplicada não reaplica (senha antiga não volta).
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'maria@empresa.com.br', 'password_reset' => true, 'password_hash' => $p3, 'base_auth_version' => 2,
], 41, true);
confere($porEmail('maria@empresa.com.br')['password_hash'] === $p2, 'Reenvio de edição não reaplica.');

// 14. PC antigo (sem e-mail/hash, ou sem versão): aceito sem aplicar e sem exceção.
try {
    $a = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_CRIADO', ['company_id' => 9, 'role' => 'USUARIO'], 50, false);
    $b = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', ['company_id' => 9, 'role' => 'USUARIO', 'active' => 1, 'password_reset' => false], 2, false);
    $c = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
        'email' => 'joao@empresa.com.br', 'remote_user_id' => 2, 'name' => 'Velho', 'role' => 'USUARIO', 'active' => false,
        'password_hash' => $p1, 'must_change_password' => false,
    ], 2, false);
    $d = $repo->aplicarEventoDoPc(9, 77, 'SENHA_ATUALIZADA', ['forced_change' => false], 2, false);
    confere($a['resultado'] === 'ignorado_payload_incompleto' && $b['resultado'] === 'ignorado_payload_incompleto'
        && $c['resultado'] === 'ignorado_sem_versao' && $d['resultado'] === 'ignorado_payload_incompleto', 'Payload de PC antigo é aceito sem aplicar.');
    confere($linha(2)['name'] === 'João' && (int) $linha(2)['active'] === 1, 'Payload antigo não sobrescreve a conta.');
} catch (Throwable $e) {
    confere(false, 'Payload de PC antigo não pode lançar exceção: ' . $e->getMessage());
}

// 14b. PC antigo (sem versão) com senha redefinida: só a senha vale no Central,
// como no Central antigo; nome/perfil/ativo do PC antigo não sobrescrevem.
$r = $repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'joao@empresa.com.br', 'remote_user_id' => 2, 'name' => 'Velho', 'role' => 'USUARIO', 'active' => false,
    'password_reset' => true, 'password_hash' => $p3, 'must_change_password' => true,
], 2, false);
$joao = $linha(2);
confere($r['resultado'] === 'senha_atualizada_sem_versao' && $joao['password_hash'] === $p3 && (int) $joao['must_change_password'] === 1
    && (int) $joao['auth_version'] === 7 && $joao['name'] === 'João' && (int) $joao['active'] === 1,
    'Senha redefinida em PC antigo vale no Central novo (só hash, troca obrigatória e auth_version).');
$antes = $linha(1);
$repo->aplicarEventoDoPc(9, 77, 'USUARIO_ATUALIZADO', [
    'email' => 'dono@empresa.com.br', 'remote_user_id' => 1, 'password_reset' => true, 'password_hash' => $p3,
], 48, false);
confere($linha(1) == $antes, 'PC antigo continua sem alterar a senha do ADMIN_EMPRESA.');
$db->exec("UPDATE usuarios SET password_hash = '{$p2}', must_change_password = 0, auth_version = 6 WHERE id = 2");

// 15. Instantâneo Central -> PC: só logins da empresa, com hash e auth_version.
$lista = $repo->listarParaInstantaneo(9);
$emails = array_column($lista, 'email');
confere(in_array('dono@empresa.com.br', $emails, true) && in_array('maria@empresa.com.br', $emails, true)
    && !in_array('outro@outra.com.br', $emails, true) && !in_array('master@dallogix.com.br', $emails, true), 'Instantâneo leva só logins da empresa.');
$joaoLista = array_values(array_filter($lista, static fn($u) => $u['email'] === 'joao@empresa.com.br'))[0] ?? [];
confere(($joaoLista['auth_version'] ?? 0) === 6 && ($joaoLista['active'] ?? null) === true && ($joaoLista['password_hash'] ?? '') === $p2,
    'Instantâneo leva ativo, hash e auth_version.');
$anaLista = array_values(array_filter($lista, static fn($u) => $u['email'] === 'ana@empresa.com.br'))[0] ?? [];
confere(($anaLista['active'] ?? null) === false && array_key_exists('password_hash', $anaLista) && $anaLista['password_hash'] === null,
    'Conta inativa vai ao PC sem o hash da senha.');

if ($falhas > 0) {
    exit(1);
}
echo "ok usuarios-sincronizacao-central\n";
