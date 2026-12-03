import assert from "node:assert/strict";
import test from "node:test";

const { ordenarItensCarregamento } = await import("../interface/telas/operacao/operacao.js");

const item = (name, loaded, planned) => ({ name, loaded_quantity: loaded, planned_quantity: planned });

test("itens do romaneio: o que está carregando fica em cima e o concluído desce", () => {
  const ordem = ordenarItensCarregamento([
    item("A", 2, 2),
    item("B", 0, 2),
    item("C", 1, 2),
    item("D", 0, 2),
    item("E", 3, 2),
  ]).map((i) => i.name);
  assert.deepEqual(ordem, ["E", "C", "B", "D", "A"]);
});

test("ordem original do romaneio é mantida dentro de cada grupo", () => {
  const ordem = ordenarItensCarregamento([item("A", 2, 2), item("B", 2, 2), item("C", 0, 1), item("D", 0, 1)]).map((i) => i.name);
  assert.deepEqual(ordem, ["C", "D", "A", "B"]);
});

test("lista vazia e quantidades ausentes não quebram a tela", () => {
  assert.deepEqual(ordenarItensCarregamento([]), []);
  assert.equal(ordenarItensCarregamento([{ name: "X" }])[0].name, "X");
});
