-- Modo "leitor" (PDV de mercado, TRACE_SCANNER_LINK_MODE=leitor): cada resultado
-- do leitor é uma saca e o pulso M2052 do CLP fica só como conferência. O pulso
-- não entra em eventos_sensor (não vira passagem, falha, foto, janela de foto
-- nem vai ao Central); fica aqui só para comparar o total de pulsos com o total
-- de sacas no relatório de auditoria. event_uuid único: o reenvio do Node-RED
-- (fila local) não conta duas vezes.
CREATE TABLE IF NOT EXISTS pulsos_conferencia (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  carregamento_id BIGINT UNSIGNED NOT NULL,
  equipment_id BIGINT UNSIGNED NOT NULL,
  event_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_at_epoch_ms BIGINT UNSIGNED NOT NULL COMMENT 'Horário do pulso no gateway (epoch ms)',
  sensor_source VARCHAR(16) NULL COMMENT 'COUNTER quando veio do contador do CLP',
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY uq_pulsos_conferencia_evento (event_uuid),
  KEY idx_pulsos_conferencia_carregamento (carregamento_id, event_at_epoch_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Pulsos M2052 gravados só para conferência no modo leitor';
