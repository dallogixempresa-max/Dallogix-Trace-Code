<?php
declare(strict_types=1);

// Logins no PC industrial (achados de usuários): o instantâneo do Central traz
// criação, desativação, perfil e troca de senha para todas as Dalas e encerra as
// sessões locais; o vínculo devolvido pelo Central grava remote_user_id no login
// criado no PC (o login passa a consultar o Central); a edição no PC leva só o
// que mudou e a versão de partida; logins criados antes desta versão vão uma vez.

require_once __DIR__ . '/../servidor/src/Persistencia/RepositorioUsuariosSincronizacao.php';
require_once __DIR__ . '/../servidor/src/Persistencia/RepositorioPayloadSincronizacao.php';
require_once __DIR__ . '/../servidor/src/Persistencia/RepositorioMapeamentosSincronizacao.php';

use App\Persistencia\RepositorioMapeamentosSincronizacao;
use App\Persistencia\RepositorioPayloadSincronizacao;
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
$db->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, event_uuid TEXT,
    aggregate_type TEXT, aggregate_id INTEGER, payload TEXT, status TEXT NOT NULL DEFAULT 'PENDENTE')");

$hash = static fn(string $senha): string => password_hash($senha, PASSWORD_BCRYPT, ['cost' => 4]);
$p1 = $hash('senha-p1');
$p1b = $hash('senha-p1'); // mesma senha, outro sal
$p2 = $hash('senha-p2');
$insert = $db->prepare('INSERT INTO usuarios (id, company_id, remote_user_id, name, email, password_hash, role, active, auth_version, remote_auth_version)
    VALUES (:id, :company_id, :remote, :name, :email, :hash, :role, :active, :version, :remote_version)');
$cria = static function (int $id, ?int $remoto, string $email, string $hash, string $perfil, ?int $versaoRemota, int $ativo = 1, int $versao = 1) use ($insert): void {
    $insert->execute(['id' => $id, 'company_id' => 9, 'remote' => $remoto, 'name' => $email, 'email' => $email, 'hash' => $hash,
        'role' => $perfil, 'active' => $ativo, 'version' => $versao, 'remote_version' => $versaoRemota]);
};
$cria(1, 501, 'ana@empresa.com.br', $p1, 'USUARIO', 3, 1, 10);          // logada agora no PC
$cria(2, 502, 'bia@empresa.com.br', $p1, 'USUARIO', 2, 1, 4);           // senha trocada no Central
$cria(3, null, 'dono@empresa.com.br', $p2, 'USUARIO', null, 1, 1);      // criada no PC com e-mail do dono
$cria(4, 504, 'caio@empresa.com.br', $p1, 'USUARIO', 1, 1, 7);          // tem edição na fila
$cria(5, 505, 'davi@empresa.com.br', $p1b, 'USUARIO', null, 1, 2);      // primeira sincronização
$cria(6, null, 'velho@empresa.com.br', $p1, 'USUARIO', null);           // criado no PC antes desta versão
$cria(7, null, 'novo@empresa.com.br', $p1, 'SUPERVISOR', 1);            // criado no PC nesta versão
$cria(8, 507, 'eva@empresa.com.br', $p1, 'SUPERVISOR', 1, 1, 3);       // edição na fila; rebaixada no Central
$cria(9, 508, 'fabio@empresa.com.br', $p1, 'USUARIO', 1, 1, 2);         // desativado no Central (sem hash)
$db->exec("INSERT INTO fila_sincronizacao (company_id, event_uuid, aggregate_type, aggregate_id, payload, status)
    VALUES (9, 'aaaaaaaa-0000-4000-8000-000000000004', 'user', 4, '{}', 'PENDENTE'),
           (9, 'aaaaaaaa-0000-4000-8000-000000000008', 'user', 8, '{}', 'ERRO')");

$linha = static function (string $email) use ($db): ?array {
    $s = $db->prepare('SELECT * FROM usuarios WHERE email = :email');
    $s->execute(['email' => $email]);
    return $s->fetch() ?: null;
};
$remoto = static fn(int $id, string $email, string $hash, string $perfil, bool $ativo, int $versao): array => [
    'id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'role' => $perfil, 'active' => $ativo,
    'password_hash' => $hash, 'must_change_password' => false, 'auth_version' => $versao,
];

$repo = new RepositorioUsuariosSincronizacao($db);
$repo->aplicarInstantaneo(9, [
    $remoto(501, 'ana@empresa.com.br', $p1, 'USUARIO', false, 4),        // desativada no Central
    $remoto(502, 'bia@empresa.com.br', $p2, 'SUPERVISOR', true, 3),      // senha e perfil trocados no Central
    $remoto(503, 'pedro@empresa.com.br', $p2, 'USUARIO', true, 1),       // criado no Central, nunca entrou no PC
    $remoto(500, 'dono@empresa.com.br', $p1, 'ADMIN_EMPRESA', true, 1),  // dono real
    $remoto(504, 'caio@empresa.com.br', $p2, 'USUARIO', false, 2),
    $remoto(505, 'davi@empresa.com.br', $p1, 'USUARIO', true, 1),
    $remoto(506, 'inativo@empresa.com.br', $p1, 'USUARIO', false, 1),
    $remoto(507, 'eva@empresa.com.br', $p2, 'USUARIO', true, 2),
    ['password_hash' => null] + $remoto(508, 'fabio@empresa.com.br', $p2, 'USUARIO', false, 2),
    ['id' => 600, 'email' => 'master@dallogix.com.br', 'role' => 'ADMIN_DALLOGIX', 'active' => true, 'password_hash' => $p1, 'auth_version' => 1],
    ['id' => 601, 'email' => 'semhash@empresa.com.br', 'role' => 'USUARIO', 'active' => true, 'auth_version' => 1],
]);

$ana = $linha('ana@empresa.com.br');
confere((int) $ana['active'] === 0 && (int) $ana['auth_version'] === 11 && (int) $ana['remote_auth_version'] === 4,
    'Desativação no Central chega ao PC e encerra a sessão aberta (auth_version local+1).');
$bia = $linha('bia@empresa.com.br');
confere($bia['password_hash'] === $p2 && $bia['role'] === 'SUPERVISOR' && (int) $bia['auth_version'] === 5,
    'Senha e perfil trocados no Central chegam ao PC e encerram a sessão.');
$pedro = $linha('pedro@empresa.com.br');
confere($pedro !== null && (int) $pedro['remote_user_id'] === 503 && $pedro['password_hash'] === $p2 && (int) $pedro['active'] === 1,
    'Login criado no Central entra no PC sem esperar login online.');
$dono = $linha('dono@empresa.com.br');
confere((int) $dono['remote_user_id'] === 500 && $dono['password_hash'] === $p1 && $dono['role'] === 'ADMIN_EMPRESA',
    'Login local com e-mail do dono passa a obedecer à conta do Central (sem tomada de conta).');
$caio = $linha('caio@empresa.com.br');
confere((int) $caio['active'] === 0 && $caio['password_hash'] === $p1 && (int) $caio['remote_auth_version'] === 1
    && (int) $caio['auth_version'] === 8,
    'Login com edição na fila mantém a senha local, mas a desativação do Central vale e encerra a sessão.');
$eva = $linha('eva@empresa.com.br');
confere($eva['role'] === 'USUARIO' && $eva['password_hash'] === $p1 && $eva['name'] === 'eva@empresa.com.br'
    && (int) $eva['auth_version'] === 4 && (int) $eva['remote_auth_version'] === 1,
    'Rebaixamento de perfil no Central vale mesmo com evento preso na fila; nome e senha locais ficam.');
$fabio = $linha('fabio@empresa.com.br');
confere((int) $fabio['active'] === 0 && $fabio['password_hash'] === $p1 && (int) $fabio['auth_version'] === 3,
    'Conta inativa chega sem hash: o PC só desativa, sem trocar o hash local.');
$davi = $linha('davi@empresa.com.br');
confere($davi['password_hash'] === $p1 && (int) $davi['auth_version'] === 2 && (int) $davi['remote_auth_version'] === 1,
    'Primeira sincronização (só o sal do hash difere) não derruba o operador.');
confere($linha('inativo@empresa.com.br') === null && $linha('master@dallogix.com.br') === null && $linha('semhash@empresa.com.br') === null,
    'Não cria no PC login inativo, Master ou registro incompleto.');

// Login criado no PC antes desta versão vai ao Central uma única vez.
$enviados = $repo->reenviarCriadosSomenteNoPc(9);
$enviados += $repo->reenviarCriadosSomenteNoPc(9);
$fila = $db->query("SELECT aggregate_id, payload FROM fila_sincronizacao WHERE aggregate_id = 6")->fetchAll();
confere($enviados === 1 && count($fila) === 1 && json_decode($fila[0]['payload'], true)['action'] === 'USUARIO_CRIADO',
    'Login criado no PC na versão antiga é enviado ao Central uma vez.');
confere((int) $linha('velho@empresa.com.br')['remote_auth_version'] === 1, 'Envio único marcado.');
confere($db->query("SELECT COUNT(*) FROM fila_sincronizacao WHERE aggregate_id IN (3, 7)")->fetchColumn() == 0,
    'Login já vinculado ou já criado nesta versão não é reenviado.');

// Vínculo devolvido pelo Central grava remote_user_id (login passa a consultar o Central).
$mapeamentos = new RepositorioMapeamentosSincronizacao($db);
$mapeamentos->aplicar(
    [['event_uuid' => 'bbbbbbbb-0000-4000-8000-000000000007', 'company_id' => 9]],
    ['data' => ['mappings' => [[
        'event_uuid' => 'bbbbbbbb-0000-4000-8000-000000000007', 'aggregate_type' => 'user', 'aggregate_id' => 7,
        'local' => ['user_id' => 7], 'remote' => ['user_id' => 707, 'auth_version' => 1],
    ]]]],
);
confere((int) $linha('novo@empresa.com.br')['remote_user_id'] === 707, 'Login criado no PC recebe o id central.');
$db->exec("UPDATE usuarios SET remote_auth_version = 3 WHERE id = 7");
$repo->aplicarMapeamento(9, 7, 707, 2);
confere((int) $linha('novo@empresa.com.br')['remote_auth_version'] === 3, 'Vínculo não recua a versão já antecipada por edição na fila.');
$repo->aplicarMapeamento(9, 6, 707, 1);
confere($linha('velho@empresa.com.br')['remote_user_id'] === null, 'Id central já usado por outro login local não é duplicado.');

// Envio da edição: só o que mudou; hash só quando a senha foi redefinida.
$payload = new RepositorioPayloadSincronizacao($db);
$evento = static fn(string $acao, int $id, array $dados): array => [
    'company_id' => 9, 'aggregate_id' => $id, 'payload' => json_encode(['action' => $acao, 'data' => $dados]),
];
$soNome = $payload->prepararEvento($evento('USUARIO_ATUALIZADO', 1, [
    'name' => 'Ana', 'role' => 'USUARIO', 'active' => 1, 'password_reset' => false, 'name_changed' => true,
    'role_changed' => false, 'active_changed' => false, 'base_auth_version' => 3,
]));
confere(!array_key_exists('password_hash', $soNome['data']) && $soNome['data']['active'] === 1
    && $soNome['data']['email'] === 'ana@empresa.com.br' && $soNome['data']['remote_user_id'] === 501
    && $soNome['data']['base_auth_version'] === 3,
    'Edição só do nome não leva hash nem o ativo atual do cache; leva e-mail, id central e versão.');
$senha = $payload->prepararEvento($evento('SENHA_ATUALIZADA', 2, ['forced_change' => false, 'base_auth_version' => 3]));
confere(($senha['data']['password_hash'] ?? '') === $p2 && $senha['data']['email'] === 'bia@empresa.com.br'
    && $senha['data']['remote_user_id'] === 502, 'Troca da própria senha vai ao Central com hash, e-mail e id central.');
$criado = $payload->prepararEvento($evento('USUARIO_CRIADO', 6, ['company_id' => 9, 'role' => 'USUARIO']));
confere(($criado['data']['password_hash'] ?? '') === $p1 && $criado['data']['email'] === 'velho@empresa.com.br',
    'Criação vai com e-mail e hash.');

if ($falhas > 0) {
    exit(1);
}
echo "ok usuarios-sincronizacao-pc\n";
