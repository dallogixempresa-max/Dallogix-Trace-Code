-- Parada da meta do romaneio: a pausa é criada quando a última saca passa no
-- sensor, mas só é entregue ao CLP depois que essa saca chega ao leitor
-- (TRACE_GOAL_STOP_DELAY_MS). Antes, a esteira parava antes do leitor e a
-- última saca ficava sem código. NULL = entregar na hora (demais comandos).
-- A aplicação da migration não é transacional: se ela for interrompida antes
-- do registro em schema_migrations, a coluna já criada é ignorada na repetição.
SET @trace_086_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'solicitacoes_comandos_clp'
     AND column_name = 'liberar_apos') = 0,
  'ALTER TABLE solicitacoes_comandos_clp ADD COLUMN liberar_apos DATETIME(3) NULL AFTER requested_at',
  'SELECT 1'
);
PREPARE trace_086_stmt FROM @trace_086_sql;
EXECUTE trace_086_stmt;
DEALLOCATE PREPARE trace_086_stmt;
