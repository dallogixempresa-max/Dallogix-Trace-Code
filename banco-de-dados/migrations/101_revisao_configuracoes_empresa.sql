-- Configurações da empresa sincronizam por revisão (como acoes_dala), não pelo
-- relógio do PC industrial.
-- sync_revisao: no Central, conta cada mudança (do administrador ou recebida
--   de um PC). No PC, guarda a última revisão do Central já aplicada; o evento
--   CONFIGURACAO_ATUALIZADA leva essa revisão como base_revisao e o Central
--   descarta (com aviso em logs_erros) a mudança baseada em revisão anterior.
-- Idempotente: a coluna já criada é ignorada na repetição.
SET @trace_101_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'configuracoes_empresa'
     AND column_name = 'sync_revisao') = 0,
  'ALTER TABLE configuracoes_empresa ADD COLUMN sync_revisao INT UNSIGNED NOT NULL DEFAULT 0',
  'SELECT 1'
);
PREPARE trace_101_stmt FROM @trace_101_sql;
EXECUTE trace_101_stmt;
DEALLOCATE PREPARE trace_101_stmt;
