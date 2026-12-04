-- Comandos dados no PC (ligar, pausar, emergência, reversão, paradas
-- automáticas) passam a aparecer no histórico do Central. O Central grava uma
-- cópia já concluída (APLICADO, REJEITADO ou ERRO), identificada pela
-- instalação e pelo id do comando no PC; ela nunca fica PENDENTE e por isso
-- nunca é enviada de volta ao PC. Colunas NULL nas linhas existentes.
SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS trace_comandos_clp_origem_pc;
DELIMITER //
CREATE PROCEDURE trace_comandos_clp_origem_pc()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'solicitacoes_comandos_clp'
      AND column_name = 'source_installation_id'
  ) THEN
    ALTER TABLE solicitacoes_comandos_clp
      ADD COLUMN source_installation_id BIGINT UNSIGNED NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'solicitacoes_comandos_clp'
      AND column_name = 'source_command_id'
  ) THEN
    ALTER TABLE solicitacoes_comandos_clp
      ADD COLUMN source_command_id BIGINT UNSIGNED NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'solicitacoes_comandos_clp'
      AND index_name = 'uq_comando_origem_pc'
  ) THEN
    ALTER TABLE solicitacoes_comandos_clp
      ADD UNIQUE KEY uq_comando_origem_pc (company_id, source_installation_id, source_command_id);
  END IF;
END//
DELIMITER ;

CALL trace_comandos_clp_origem_pc();
DROP PROCEDURE trace_comandos_clp_origem_pc;
