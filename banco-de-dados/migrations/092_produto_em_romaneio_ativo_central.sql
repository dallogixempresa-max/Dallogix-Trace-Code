-- O PC industrial só tem os romaneios da própria Dala. O instantâneo do Central
-- informa se o produto está em romaneio ativo de qualquer Dala, e o PC recusa a
-- exclusão como o Central recusa. No Central a coluna fica sempre 0.

SET NAMES utf8mb4;

-- Uma execução interrompida entre o CREATE e o DROP não pode travar a próxima.
DROP PROCEDURE IF EXISTS trace_produto_em_romaneio_ativo_central;

DELIMITER //
CREATE PROCEDURE trace_produto_em_romaneio_ativo_central()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'produtos'
      AND column_name = 'central_romaneio_ativo'
  ) THEN
    ALTER TABLE produtos
      ADD COLUMN central_romaneio_ativo TINYINT(1) NOT NULL DEFAULT 0;
  END IF;
END//
DELIMITER ;

CALL trace_produto_em_romaneio_ativo_central();
DROP PROCEDURE IF EXISTS trace_produto_em_romaneio_ativo_central;
