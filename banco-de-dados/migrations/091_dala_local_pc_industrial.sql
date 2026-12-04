-- Dalas/PCs: identificador da Dala local de um PC ativado que foi desvinculado
-- no Central. O PC mantém essa Dala na própria base e só sincroniza com a Dala
-- do Central de mesmo identificador; o vínculo a uma Dala de identificador
-- diferente travaria o instantâneo e todo o lote de eventos desse PC.
-- NULL = o PC não tem Dala local conhecida (nunca vinculou ou excluiu a sua).
-- Idempotente: a coluna já criada é ignorada na repetição.
SET @trace_091_sql = IF(
  (SELECT COUNT(*) FROM information_schema.columns
   WHERE table_schema = DATABASE()
     AND table_name = 'instalacoes_industriais'
     AND column_name = 'last_equipment_code') = 0,
  'ALTER TABLE instalacoes_industriais ADD COLUMN last_equipment_code VARCHAR(64) NULL DEFAULT NULL',
  'SELECT 1'
);
PREPARE trace_091_stmt FROM @trace_091_sql;
EXECUTE trace_091_stmt;
DEALLOCATE PREPARE trace_091_stmt;
