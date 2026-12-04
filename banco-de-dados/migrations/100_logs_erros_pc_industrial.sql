-- Logs de erro dos PCs industriais no Central: cada PC envia no heartbeat os
-- logs_erros locais (quedas de CLP/sensor/leitor/scanner, romaneio central
-- ignorado, exceções). O Central guarda por instalação até qual id do PC já
-- recebeu, para não duplicar nem reenviar sem fim. Idempotente: a coluna já
-- criada é ignorada na repetição.
SET @trace_100_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'instalacoes_industriais'
     AND column_name = 'last_error_log_id') = 0,
  'ALTER TABLE instalacoes_industriais ADD COLUMN last_error_log_id BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER last_delivered_queue_id',
  'SELECT 1'
);
PREPARE trace_100_stmt FROM @trace_100_sql;
EXECUTE trace_100_stmt;
DEALLOCATE PREPARE trace_100_stmt;
