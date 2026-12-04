-- Logins da empresa em sincronia entre o Central e os PCs industriais.
-- source_installation_id (Central): PC que criou o login pela sincronização; só
--   esse PC (ou um PC que já conhece o id central) pode alterá-lo por evento.
-- remote_auth_version (PC): auth_version do Central que o PC conhece. Uma edição
--   feita no PC leva essa versão e o Central recusa se ela estiver velha.
-- Colunas novas e opcionais (NULL): não alteram nenhum dado existente.
-- A aplicação da migration não é transacional: se ela for interrompida antes
-- do registro em schema_migrations, a coluna já criada é ignorada na repetição.
SET @trace_094_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'usuarios'
     AND column_name = 'source_installation_id') = 0,
  'ALTER TABLE usuarios ADD COLUMN source_installation_id BIGINT UNSIGNED NULL AFTER remote_user_id',
  'SELECT 1'
);
PREPARE trace_094_stmt FROM @trace_094_sql;
EXECUTE trace_094_stmt;
DEALLOCATE PREPARE trace_094_stmt;

SET @trace_094_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'usuarios'
     AND column_name = 'remote_auth_version') = 0,
  'ALTER TABLE usuarios ADD COLUMN remote_auth_version INT UNSIGNED NULL AFTER auth_version',
  'SELECT 1'
);
PREPARE trace_094_stmt FROM @trace_094_sql;
EXECUTE trace_094_stmt;
DEALLOCATE PREPARE trace_094_stmt;
