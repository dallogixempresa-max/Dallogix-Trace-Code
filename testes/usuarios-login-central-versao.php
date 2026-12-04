<?php
declare(strict_types=1);

// Login online no PC logo após o admin trocar a senha no Central (auth_version
// v -> v+1) e antes de o instantâneo chegar: o PC grava a versão devolvida pelo
// Central ao provisionar. O instantâneo seguinte traz o hash do Central (outro
// sal) com a mesma versão e não encerra a sessão que acabou de entrar.

require_once __DIR__ . '/../servidor/src/Aplicacao/AutenticadorContaEmpresaLocal.php';
require_once __DIR__ . '/../servidor/src/Persistencia/RepositorioUsuariosSincronizacao.php';

use App\Aplicacao\AutenticadorContaEmpresaLocal;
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

/** SQLite não tem FOR UPDATE nem INSERT IGNORE (sintaxe MySQL do provisionamento). */
final class PdoSqliteMysql extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace([' FOR UPDATE', 'INSERT IGNORE'], ['', 'INSERT OR IGNORE'], $query);
        return parent::prepare($query, $options);
    }
}

$db = new PdoSqliteMysql('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec("CREATE TABLE empresas (id INTEGER PRIMARY KEY, login_domain TEXT NULL)");
$db->exec("INSERT INTO empresas (id, login_domain) VALUES (9, 'empresa.com.br')");
$db->exec("CREATE TABLE usuarios (
    id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER NULL, remote_user_id INTEGER NULL UNIQUE,
    source_installation_id INTEGER NULL, name TEXT NOT NULL, email TEXT NOT NULL UNIQUE,
    password_hash TEXT NOT NULL, role TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1,
    must_change_password INTEGER NOT NULL DEFAULT 0, auth_version INTEGER NOT NULL DEFAULT 1,
    remote_auth_version INTEGER NULL)");
$db->exec("CREATE TABLE fila_sincronizacao (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, event_uuid TEXT,
    aggregate_type TEXT, aggregate_id INTEGER, payload TEXT, status TEXT NOT NULL DEFAULT 'PENDENTE')");

$hash = static fn(string $senha): string => password_hash($senha, PASSWORD_DEFAULT);
$db->prepare("INSERT INTO usuarios (id, company_id, remote_user_id, name, email, password_hash, role, active, auth_version, remote_auth_version)
    VALUES (1, 9, 501, 'Ana', 'ana@empresa.com.br', :hash, 'USUARIO', 1, 10, 3)")->execute(['hash' => $hash('senha-velha')]);
$db->prepare("INSERT INTO usuarios (id, company_id, remote_user_id, name, email, password_hash, role, active, auth_version, remote_auth_version)
    VALUES (2, 9, 502, 'Bia', 'bia@empresa.com.br', :hash, 'USUARIO', 1, 4, 6)")->execute(['hash' => $hash('senha-velha')]);

$linha = static function (string $email) use ($db): array {
    $s = $db->prepare('SELECT * FROM usuarios WHERE email = :email');
    $s->execute(['email' => $email]);
    return $s->fetch();
};
$autenticacao = static fn(int $remoteId, string $email, string $nome, ?int $versao): array => [
    'status' => 'authenticated',
    'user' => ['id' => $remoteId, 'company_id' => 90, 'name' => $nome, 'email' => $email, 'role' => 'USUARIO',
        'must_change_password' => false],
    'company_id' => 9,
    'remote_user_id' => $remoteId,
    'remote_auth_version' => $versao,
];

$autenticador = new AutenticadorContaEmpresaLocal();

// 1) Senha trocada no Central (versão 3 -> 4); operador entra no PC antes do instantâneo.
$sessao = $autenticador->provisionar($db, $autenticacao(501, 'ana@empresa.com.br', 'Ana', 4), 'senha-nova');
$ana = $linha('ana@empresa.com.br');
confere(is_array($sessao) && password_verify('senha-nova', $ana['password_hash']),
    'Login online grava a senha nova autenticada pelo Central.');
confere((int) $ana['remote_auth_version'] === 4, 'Provisionamento grava a auth_version devolvida pelo Central.');
$versaoSessao = (int) $sessao['auth_version'];

// Instantâneo seguinte: mesmo segredo, hash do Central (outro sal), mesma versão.
(new RepositorioUsuariosSincronizacao($db))->aplicarInstantaneo(9, [[
    'id' => 501, 'name' => 'Ana', 'email' => 'ana@empresa.com.br', 'role' => 'USUARIO', 'active' => true,
    'password_hash' => $hash('senha-nova'), 'must_change_password' => false, 'auth_version' => 4,
]]);
$ana = $linha('ana@empresa.com.br');
confere((int) $ana['auth_version'] === $versaoSessao,
    'Instantâneo após login online não incrementa auth_version local (sessão recém-aberta continua).');
confere((int) $ana['remote_auth_version'] === 4, 'Versão remota segue a do Central.');

// 2) Versão já antecipada por edição na fila (6) não recua para a do Central (5).
$autenticador->provisionar($db, $autenticacao(502, 'bia@empresa.com.br', 'Bia', 5), 'senha-velha');
confere((int) $linha('bia@empresa.com.br')['remote_auth_version'] === 6, 'Provisionamento nunca recua a versão conhecida.');

// 3) Central antigo (sem auth_version na resposta): versão local fica como estava.
$autenticador->provisionar($db, $autenticacao(502, 'bia@empresa.com.br', 'Bia Souza', null), 'senha-velha');
$bia = $linha('bia@empresa.com.br');
confere($bia['name'] === 'Bia Souza' && (int) $bia['remote_auth_version'] === 6,
    'Resposta sem auth_version (Central antigo) continua aceita sem mexer na versão.');

// 4) Login novo no PC nasce com a versão do Central.
$autenticador->provisionar($db, $autenticacao(503, 'caio@empresa.com.br', 'Caio', 2), 'senha-caio');
confere((int) $linha('caio@empresa.com.br')['remote_auth_version'] === 2, 'Login criado pelo provisionamento já conhece a versão do Central.');

// O Central devolve a versão na resposta de login e o PC a lê.
$login = (string) file_get_contents(__DIR__ . '/../servidor/api/autenticacao/login.php');
confere(preg_match('/"auth_version" => \(int\) \$usuario\["auth_version"\]/', $login) === 1,
    'login.php devolve auth_version na resposta.');
$fonte = (string) file_get_contents(__DIR__ . '/../servidor/src/Aplicacao/AutenticadorContaEmpresaLocal.php');
confere(str_contains($fonte, '$decoded["auth_version"]') && str_contains($fonte, '"remote_auth_version" =>'),
    'Autenticação central repassa auth_version ao provisionamento.');

if ($falhas > 0) {
    exit(1);
}
echo "OK usuarios-login-central-versao\n";
