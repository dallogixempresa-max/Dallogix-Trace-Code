-- Ocorrências (manuais e automáticas) e retornos registrados no PC passam a
-- ser gravados também no Central, a partir dos eventos de sincronização.
-- sync_event_uuid torna o recebimento idempotente (reenvio não duplica);
-- source_* guardam a origem no PC para aplicar mudanças posteriores, como a
-- troca de FALHA_SEM_LEITURA por LEITURA_ERRO_SUBSTITUIDA. Todas as colunas
-- aceitam NULL: linhas já existentes e as gravadas no próprio PC não mudam.
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS trace_ocorrencias_retornos_sincronizados;
DELIMITER //
CREATE PROCEDURE trace_ocorrencias_retornos_sincronizados()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'ocorrencias'
      AND column_name = 'sync_event_uuid'
  ) THEN
    ALTER TABLE ocorrencias
      ADD COLUMN sync_event_uuid VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'ocorrencias'
      AND column_name = 'source_installation_id'
  ) THEN
    ALTER TABLE ocorrencias
      ADD COLUMN source_installation_id BIGINT UNSIGNED NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'ocorrencias'
      AND column_name = 'source_ocorrencia_id'
  ) THEN
    ALTER TABLE ocorrencias
      ADD COLUMN source_ocorrencia_id BIGINT UNSIGNED NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'ocorrencias'
      AND index_name = 'uq_ocorrencia_sync_evento'
  ) THEN
    ALTER TABLE ocorrencias
      ADD UNIQUE KEY uq_ocorrencia_sync_evento (company_id, sync_event_uuid);
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'ocorrencias'
      AND index_name = 'idx_ocorrencia_origem'
  ) THEN
    ALTER TABLE ocorrencias
      ADD KEY idx_ocorrencia_origem (source_installation_id, source_ocorrencia_id);
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'retornos'
      AND column_name = 'sync_event_uuid'
  ) THEN
    ALTER TABLE retornos
      ADD COLUMN sync_event_uuid VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'retornos'
      AND index_name = 'uq_retorno_sync_evento'
  ) THEN
    ALTER TABLE retornos
      ADD UNIQUE KEY uq_retorno_sync_evento (sync_event_uuid);
  END IF;
END//
DELIMITER ;

CALL trace_ocorrencias_retornos_sincronizados();
DROP PROCEDURE trace_ocorrencias_retornos_sincronizados;
