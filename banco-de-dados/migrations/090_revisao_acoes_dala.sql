-- Ações e gatilhos da Dala sincronizam nos dois sentidos (Central <-> PC).
-- acoes_revisao: no Central, conta cada mudança da configuração (do admin ou
--   recebida do PC); 0 = o Central ainda não conhece a configuração do PC, que
--   então envia a sua. No PC, guarda a última revisão do Central já aplicada.
-- acoes_revisao_admin: só no Central, revisão da última mudança feita pelo
--   administrador. Uma mudança do PC baseada em revisão anterior a ela é
--   descartada (o PC recebe a do admin pelo instantâneo).
-- Idempotente: a coluna já criada é ignorada na repetição.
SET @trace_090_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'equipamentos'
     AND column_name = 'acoes_revisao') = 0,
  'ALTER TABLE equipamentos ADD COLUMN acoes_revisao INT UNSIGNED NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE trace_090_stmt FROM @trace_090_sql;
EXECUTE trace_090_stmt;
DEALLOCATE PREPARE trace_090_stmt;

SET @trace_090_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'equipamentos'
     AND column_name = 'acoes_revisao_admin') = 0,
  'ALTER TABLE equipamentos ADD COLUMN acoes_revisao_admin INT UNSIGNED NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE trace_090_stmt FROM @trace_090_sql;
EXECUTE trace_090_stmt;
DEALLOCATE PREPARE trace_090_stmt;
