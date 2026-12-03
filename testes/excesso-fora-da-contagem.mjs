import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import test from "node:test";

// Regra do dono: saca a mais (produto já completo ou romaneio já completo) ou
// produto fora do romaneio NÃO soma na contagem, nem por um instante. A esteira
// para, o operador é avisado, retira a saca e libera. A ocorrência continua no
// relatório, nas fotos e nos alertas; só a CONTAGEM da carga a exclui.
const ler = (caminho) => readFile(new URL(`../servidor/${caminho}`, import.meta.url), "utf8");
const monitoramento = await ler("src/Persistencia/RepositorioMonitoramento.php");
const resumo = await ler("api/operacoes/resumo_carregamento.php");
const romaneios = await ler("api/romaneios/romaneios.php");
const encerrar = await ler("api/operacoes/encerrar_carregamento.php");
const relatorio = await ler("api/relatorios/relatorio_auditoria.php");
const sincronizacao = await ler("api/sincronizacao/sincronizacao_eventos.php");

// Pulso que conta só depois de classificado: a leitura ligada a ele conta na meta.
const passagemClassificada = /AND EXISTS \(SELECT 1 FROM leituras lc WHERE lc\.sensor_event_id = s[e]?\.id AND lc\.conta_na_meta = 1\)/;

test("sacas detectadas na tela da operação só contam passagens já classificadas como carga", () => {
  const cte = monitoramento.match(/eventos_detectados AS \(([\s\S]*?)GROUP BY se\.carregamento_id/)?.[1] || "";
  assert.match(cte, /se\.conta_na_meta = 1/);
  assert.match(cte, passagemClassificada);
});

test("resumo do carregamento e detalhe do romaneio usam a mesma regra para sacas detectadas", () => {
  const sacas = resumo.match(/\(SELECT COUNT\(\*\) FROM eventos_sensor s([\s\S]*?)\) AS sacas_detectadas/)?.[1] || "";
  assert.match(sacas, passagemClassificada);
  const detectadas = romaneios.match(/COALESCE\(\(SELECT COUNT\(\*\) FROM eventos_sensor s ([^\n]*?)\), 0\) AS detected_quantity/)?.[1] || "";
  assert.match(detectadas, passagemClassificada);
});

test("finalizar por meta não aceita o pulso de uma saca a mais ainda sem resultado", () => {
  const consulta = encerrar.match(/\$loadingDetectedQuantityStatement = \$pdo->prepare\(([\s\S]*?)\);/)?.[1] || "";
  assert.match(consulta, /s\.conta_na_meta = 1/);
  assert.match(consulta, passagemClassificada);
});

test("contador 'Scanner: N sacas com código' exclui a saca a mais com produto do romaneio", () => {
  const cte = monitoramento.match(/leituras_scanner AS \(([\s\S]*?)GROUP BY l\.carregamento_id/)?.[1] || "";
  assert.match(cte, /l\.conta_na_meta = 1/);
  const doResumo = resumo.match(/\$data\["leituras_scanner"\] = \$count\(([\s\S]*?)\);/)?.[1] || "";
  assert.match(doResumo, /conta_na_meta = 1/);
  const doRelatorio = relatorio.match(/\$scannerCount = \$pdo->prepare\(([\s\S]*?)\);/)?.[1] || "";
  assert.match(doRelatorio, /conta_na_meta = 1/);
});

test("'Leituras válidas registradas' (Alertas) separa a leitura VALIDO que não conta", () => {
  const consulta = monitoramento.match(/function contarLeituras[\s\S]*?\{([\s\S]*?)\n    \}/)?.[1] || "";
  assert.match(consulta, /WHEN l\.result = 'VALIDO' AND l\.conta_na_meta <> 1\s+THEN 'VALIDO_NAO_CONTADO'/);
});

test("Central: leitura que chega antes da passagem não soma +1 para depois descontar", () => {
  const bloco = sincronizacao.match(/\$resolvedSensorEvent = \$findSensorEvent->fetch\(PDO::FETCH_ASSOC\);([\s\S]*?)\$findSyncedReading = /)?.[1] || "";
  assert.match(bloco, /\$readingCountsTowardPlan = \$resolvedSensorEvent !== false\s+&& in_array/);
  assert.doesNotMatch(bloco, /if \(\$resolvedSensorEvent !== false\) \{/);
});

test("a ocorrência continua registrada para relatório, foto e alerta", () => {
  // O relatório ainda lista a saca não contabilizada e o produto incorreto.
  assert.match(relatorio, /"Saco excedente"/);
  assert.match(relatorio, /"\$reason · não contabilizada"/);
  assert.match(relatorio, /l\.result = 'PRODUTO_INCORRETO'/);
});

test("relatório: 'Sacas detectadas pelo sensor M2052' não conta nem numera pulso ainda sem resultado", () => {
  const consulta = relatorio.match(/\$passageQuery = \$pdo->prepare\(([\s\S]*?)\);\n/)?.[1] || "";
  assert.match(consulta, /l\.conta_na_meta = 1\) AS classificada_na_carga/);
  const laco = relatorio.match(/foreach \(\$passages as \$passage\) \{([\s\S]*?)\n    \}\n/)?.[1] || "";
  const filtro = laco.indexOf('(int) $passage["classificada_na_carga"] !== 1');
  assert.ok(filtro > 0, "o laço filtra a passagem não classificada");
  assert.ok(filtro < laco.indexOf('$operationSummary["passages"]++'), "o filtro vem antes da contagem");
  assert.ok(filtro < laco.indexOf("$passageNumbers[$loadingId] = "), "o filtro vem antes da numeração 'Saco N'");
});
