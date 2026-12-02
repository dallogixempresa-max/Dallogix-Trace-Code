# Interface CLP ↔ Trace

Documento para a equipe que programa o CLP. Descreve **o que o Trace lê do
CLP, o que escreve nele, com que frequência e como processa cada sinal**.
Tudo aqui foi tirado do código (branch `fix/m2052-conexao-persistente`,
25/11/2026). A tabela da seção 6 diz, para cada tempo, se é fixo ou
configurável por cliente.

## 1. Caminho dos dados

```
Sensor de passagem ──► CLP ──Modbus TCP──► Node-RED (PC industrial) ──HTTP──► Servidor Trace (PC industrial) ──► Nuvem
                        ▲                         │
                        └──── comandos (coils) ◄──┘
Leitor Keyence ──► código de barras ──► navegador da tela de operação (HID) ──HTTP──► Servidor Trace
```

- O **Node-RED** é o único que conversa com o CLP. A leitura do sensor usa
  **uma conexão Modbus TCP mantida aberta** por CLP; o sinal de vida e cada
  escrita de comando abrem uma conexão própria e fecham em seguida. Ou seja, o
  CLP precisa aceitar **pelo menos 2 conexões simultâneas** (a do sensor + uma
  de comando ou sinal de vida).
- O **servidor Trace** recebe as passagens do Node-RED e as leituras do leitor,
  liga cada código a uma passagem, conta e decide paradas.
- O **leitor de código** não passa pelo CLP: o código chega pela tela de
  operação (leitor HID) e vai direto ao servidor.

## 2. O que o Trace LÊ do CLP

### 2.1 Sensor de passagem — modo pulso (é o modo em uso hoje)

| Item | Valor | Onde muda |
|---|---|---|
| Função Modbus | **FC1 – Read Coils** | automático no modo pulso |
| Endereço | **2052** (M2052) | `TRACE_MODBUS_SENSOR_REGISTER` |
| Unit ID | 1 | `TRACE_MODBUS_UNIT_ID` |
| IP / porta do CLP | cadastro da Dala no Trace | tela de Dalas |
| Frequência | **a cada 20 ms** | fixo no fluxo Node-RED |
| Conexão | **mantida aberta**; refeita sozinha se cair | — |
| Tempo máximo de resposta | 300 ms (depois disso a consulta é abandonada e a conexão é refeita) | fixo |
| O que conta como passagem | **borda de subida** (0 → 1) | `TRACE_SENSOR_SIGNAL_MODE` = `rising_edge` / `falling_edge` / `toggle` |
| Nível ativo | 1 | `TRACE_SENSOR_ACTIVE_LEVEL` (0 ou 1) |

Como funciona: a cada 20 ms o Node-RED lê o bit. Quando o valor anterior era 0
e o atual é 1, ele registra **uma passagem** com o horário da resposta.

**O que o CLP precisa garantir no modo pulso:**

1. **O bit precisa ficar em 1 por pelo menos ~40 ms.** A consulta é a cada
   20 ms e o CLP leva de 7 a 17 ms para responder. Um pulso mais curto pode
   cair entre duas consultas e **a saca não é contada**. (Foi isso que fez o
   carregamento 138 contar 42 em vez de 44, quando a consulta era a cada 200 ms.)
2. **Entre um pulso e o próximo, o bit precisa voltar a 0 por pelo menos
   ~40 ms.** Se dois pulsos ficarem colados, o Trace vê uma borda só e conta
   **uma saca no lugar de duas**.
3. Um pulso por saca. Repique do sensor vira saca a mais.

### 2.2 Sensor de passagem — modo contador (recomendado)

O modo contador elimina os riscos do modo pulso: **o CLP conta, o Trace só lê
o total**. Não importa a duração do pulso nem a velocidade da consulta.

| Item | Valor | Onde muda |
|---|---|---|
| Função Modbus | **FC3 – Read Holding Registers** | automático no modo contador |
| Endereço | registrador do contador (ex.: um D) | `TRACE_MODBUS_SENSOR_COUNTER_REGISTER` ou campo `modbus_sensor_counter_register` da Dala |
| Formato | inteiro **16 bits sem sinal**, +1 por saca | — |
| Virada 65535 → 0 | tratada (não perde nem inventa sacas) | — |
| Salto máximo por consulta | 20 | `TRACE_SENSOR_COUNTER_MAX_JUMP` |

Como funciona: a cada consulta o Trace compara com o valor anterior. Se subiu
2, registra 2 passagens, com os horários distribuídos entre as duas consultas.
Se subir **mais que 20** de uma vez, o Trace entende que o contador foi zerado
ou reprogramado: **ressincroniza sem contar sacas**.

**O que o CLP precisa garantir no modo contador:**

1. Somar 1 por saca, no mesmo evento do sensor que hoje gera o M2052.
2. Não zerar o contador durante um carregamento (zerar fora dele é seguro).
3. Para ativar: informar o número do registrador para configurarmos a variável.

### 2.3 Sinal de vida do CLP

O Node-RED reporta o CLP e o sensor como "online" ao servidor **a cada 1 s**.
Para o CLP ele lê um endereço de diagnóstico (padrão **2052, FC1**:
`TRACE_MODBUS_HEARTBEAT_REGISTER` / `TRACE_MODBUS_HEARTBEAT_FUNCTION`); quando
é o mesmo endereço do sensor, aproveita a própria leitura do sensor. Junto com
o sinal do sensor vai o tamanho da fila de passagens ainda não entregues.
Se o servidor ficar **mais de 5 s** sem esse sinal, considera o sensor sem
confirmação (isso, por exemplo, bloqueia o cancelamento normal de um romaneio).

## 3. O que o Trace ESCREVE no CLP

O Trace escreve **duas bobinas**, sempre com **FC5 – Write Single Coil**
(`0xFF00` = ligar, `0x0000` = desligar):

| Comando do Trace | Bobina | Valor | Quando é aceito |
|---|---|---|---|
| `INICIAR_CARREGAMENTO` | esteira (`TRACE_MODBUS_COIL_CONVEYOR_RUN`) | 1 | carregamento em PREPARANDO ou PAUSADO e sem parada por divergência pendente |
| `PAUSAR_CARREGAMENTO` | esteira (`TRACE_MODBUS_COIL_CONVEYOR_RUN`) | 0 | qualquer estado com a esteira em uso |
| `REVERSAO_ATIVAR` | reversão (`TRACE_MODBUS_COIL_REVERSAL`) | 1 | só com a esteira parada (PREPARANDO ou PAUSADO) |
| `REVERSAO_DESATIVAR` | reversão (`TRACE_MODBUS_COIL_REVERSAL`) | 0 | só com a esteira parada |

- **Confirmação:** o comando só é dado como aplicado quando o CLP devolve o
  **eco correto da escrita FC5**. Sem eco em **5 s**, o comando vira ERRO.
- **Emergência:** o Trace **não escreve nem lê** as bobinas de emergência
  (`TRACE_MODBUS_COIL_EMERGENCY` e `…_EMERGENCY_FEEDBACK`). Os endereços só
  precisam estar preenchidos para o Trace mostrar que a Dala aceita comandos.
  A emergência física é responsabilidade do CLP.
- **Travas de segurança:** nenhuma escrita acontece se o CLP físico estiver
  desabilitado (`TRACE_PHYSICAL_CLP_ENABLED`), se o mapa Modbus não estiver
  aprovado (`TRACE_IO_MAP_STATUS=APPROVED`), se o mapa for de outra Dala
  (`TRACE_MODBUS_MAP_EQUIPMENT_ID`) ou se as duas bobinas forem iguais.
- **Tempo até o CLP:** o Node-RED busca comandos pendentes **a cada 2 s**.
  Exceção: quando a meta do carregamento é atingida, o Node-RED pede a parada
  **na mesma hora**, sem esperar os 2 s, mas o servidor só a entrega depois que
  a **última saca passa pelo leitor**: trajeto sensor → leitor + 250 ms (429 ms
  com 0,125 m a 0,7 m/s), contado da passagem no sensor. Parar na hora deixava a
  última saca sem código: o CLP parava ~80 ms depois do sensor, antes de a saca
  chegar ao leitor (romaneio "3 sacas", 26/11/2026). Ajuste em
  `TRACE_GOAL_STOP_DELAY_MS` (0 = parada imediata, como antes; máximo 3000 ms).
  - O prazo só vale para a saca contada que fecha a meta. Passagem que não
    conta (excesso, saca a mais depois de uma retomada) para na hora.
  - Parada por produto incorreto ou excesso que aconteça durante a espera não
    herda o prazo: sai no primeiro pedido do Node-RED.
  - A contagem de sacas não muda: com as sacas a ~1 s uma da outra, a seguinte
    ainda não chegou ao sensor quando a esteira para.

**Paradas automáticas** (o servidor gera `PAUSAR_CARREGAMENTO` sozinho):
meta do carregamento atingida, **excesso** de um produto e **produto
incorreto** ou fora do romaneio. Depois de uma parada por divergência, a
esteira só volta a ligar após o operador confirmar a retirada da saca no PC.

## 4. O que o servidor faz com cada passagem

1. **Chega a passagem** (do Node-RED, com identificador único). Repetições do
   mesmo identificador são ignoradas, então o reenvio após falha de rede não
   duplica sacas.
2. **Conta como saca detectada** do carregamento ativo da Dala.
3. **Espera o código de barras** dessa saca (seção 5).
4. Resultado da saca:
   - código do romaneio dentro da quantidade → **válida**;
   - código acima da quantidade prevista → **excesso** → parada automática;
   - código de outro produto ou não cadastrado → **produto incorreto** →
     parada automática;
   - nenhum código até ~4,7 s depois da passagem → **sem leitura**
     (fica de fora dos itens válidos e pede foto de evidência).
5. Quando as **sacas detectadas chegam à quantidade programada**, o servidor
   pede a parada da esteira na mesma hora.

Números da tela do romaneio:

| Campo | De onde vem |
|---|---|
| Programado | soma das quantidades dos itens do romaneio |
| Sacas detectadas | passagens do sensor que contam para a meta |
| Itens válidos após retornos | leituras válidas menos sacas retornadas |
| Sacas retornadas | sacas devolvidas registradas pelo operador |

Por isso, **"sacas detectadas" maior que "itens válidos" sem retornos**
significa sacas que passaram pelo sensor mas não tiveram o código ligado a
elas, como no teste com sacas a 5 cm.

Estados do carregamento: `PREPARANDO` → `CARREGANDO` ⇄ `PAUSADO` →
`FINALIZANDO` → `FINALIZADO`, além de `EMERGENCIA`. Em `EMERGENCIA` nenhuma
leitura é aceita; com a esteira `PAUSADO` só é aceita a leitura de uma
passagem que já tinha sido detectada.

## 5. Como o código de barras é ligado à saca

O sensor fica **antes** do leitor. Para cada passagem, o servidor calcula
quando aquela saca deve chegar ao leitor e aceita leituras dentro de uma janela:

```
chegada prevista ao leitor = horário da passagem + distância sensor→leitor ÷ velocidade da esteira
janela de aceitação        = de (chegada prevista − 250 ms) até (chegada prevista + 1.500 ms)
```

| Valor | Hoje | Onde muda |
|---|---|---|
| Distância sensor → início da área de leitura | 0,125 m | `TRACE_SENSOR_TO_READER_DISTANCE_M` |
| **Velocidade da esteira** | **0,7 m/s** | `TRACE_BELT_SPEED_M_S` (0,05–5 m/s) |
| Tolerância antes da chegada | 250 ms | `TRACE_SCANNER_EARLY_TOLERANCE_MS` (0–2.000 ms) |
| Folga depois da chegada | 1.500 ms | `TRACE_SCANNER_NO_READ_TIMEOUT_MS` |
| Regra de ligação do código à passagem | pela ordem, sem tempo (`sequencial`) | `TRACE_SCANNER_LINK_MODE` (`sequencial`, `janela` ou `leitura_antes_do_pulso`) |
| Código válido substitui o ERROR da mesma saca | ligado (`1`) | `TRACE_SCANNER_VALID_REPLACES_ERROR` (`1` ou `0`; seção "Código válido prevalece sobre ERROR") |

Regras:

- **Uma passagem na janela** → o código é ligado a ela.
- **Nenhuma passagem na janela** → a tela espera até 3 s pela passagem; se não
  vier, a leitura fica como "leitura sem passagem" (saca fora da contagem).
- **Duas ou mais passagens na janela** → **recusa** com "Leitura ambígua entre
  passagens do sensor". **Desde a v1.0.285 esta regra só vale com
  `TRACE_SCANNER_LINK_MODE=janela`**; o padrão passou a ser a ligação pela ordem,
  sem tempo (seção 8).
- Passagem que não recebeu código até ~4,7 s depois vira **SEM_LEITURA**.

**Consequência para o espaçamento das sacas.** Os números abaixo valem só para
a esteira do teste (0,7 m/s, sacas de 0,60–0,70 m). Em outra esteira eles
mudam, e é por isso que esta regra precisa deixar de depender da esteira
(seção 8).

| Distância entre sacas | Resultado |
|---|---|
| 5 cm | metade ou mais das leituras recusadas (é o que aconteceu no teste: 40 válidos de 79) |
| **20 cm** | **mínimo**: sem recusas se o leitor ler todas as sacas |
| **35–45 cm** | **ideal**: sem recusas mesmo quando uma leitura falha |

Uma leitura recusada deixa a passagem aberta, e ela disputa a leitura da saca
seguinte: com sacas coladas, **um erro vira uma sequência de erros**.

## 6. Tempos e valores do software

| Tempo / valor | Hoje | Configurável? | Depende da esteira? |
|---|---|---|---|
| Consulta do sensor M2052 | 20 ms | não (fluxo Node-RED) | não |
| Tempo máximo de resposta do CLP à consulta do sensor (depois disso a conexão é refeita) | 300 ms | não | não |
| Sinal de vida do CLP e do sensor | 1 s | não | não |
| Sinal do sensor considerado recente | 5 s | não | não |
| Busca de comandos para o CLP | 2 s (imediata na meta) | não | não |
| Atraso da parada na meta (passagem no sensor → parada) | trajeto até o leitor + 250 ms (429 ms) | `TRACE_GOAL_STOP_DELAY_MS` (0–3.000) | sim |
| Prazo para o eco da escrita FC5 | 5 s | não | não |
| **Velocidade da esteira** | **0,7 m/s** | `TRACE_BELT_SPEED_M_S` | **sim** |
| Distância sensor → leitor | 0,125 m | `TRACE_SENSOR_TO_READER_DISTANCE_M` | sim |
| Tolerância antes da chegada ao leitor | 250 ms | `TRACE_SCANNER_EARLY_TOLERANCE_MS` | sim |
| Folga depois da chegada ao leitor | 1.500 ms | `TRACE_SCANNER_NO_READ_TIMEOUT_MS` (500–10.000) | sim |
| Espera da tela por uma passagem atrasada | 3 s | não | não |
| Passagem sem código vira "sem leitura" | ~4,7 s (folga + chegada + 3 s) | indireto, pela folga | sim |
| Salto máximo do contador por consulta | 20 | `TRACE_SENSOR_COUNTER_MAX_JUMP` | não |

**Os tempos que dependem da esteira estão todos na ligação do código de barras
à saca (seção 5).** É ali que o software hoje não é universal (seção 8).

## 7. Checklist para a programação do CLP

- [ ] Sensor gera **um pulso por saca**, sem repique.
- [ ] Pulso em 1 por **≥ 40 ms** e intervalo em 0 entre pulsos **≥ 40 ms** —
      ou, melhor, **contador de sacas em um registrador** (seção 2.2).
- [ ] Servidor Modbus TCP do CLP aceitando **pelo menos 2 conexões
      simultâneas** e sem derrubar a conexão do sensor, que fica sempre aberta.
- [ ] Informar ao Trace: IP, porta, unit ID, endereço do sensor (ou do
      contador) e endereços das coils de comando.
- [ ] Sacas com **pelo menos 20 cm** entre si no ponto do leitor (ideal 35–45 cm).
- [ ] Informar a **velocidade real da esteira** e a **distância sensor → leitor**
      de cada cliente.

## 8. O que hoje não é universal no software

**Hoje:** o código de barras é ligado à saca **pelo horário**. O software
calcula quando cada saca chega ao leitor usando a velocidade da esteira e a
distância sensor → leitor, e aceita leituras numa janela de 1,5 s.

**Já resolvido nesta versão:**

- a velocidade da esteira (`TRACE_BELT_SPEED_M_S`) e a tolerância
  (`TRACE_SCANNER_EARLY_TOLERANCE_MS`) passaram a ser **configuração do
  cliente**: mudar a esteira não exige mais mudar o código.

**Testado e descartado:** uma "regra física" (tirar da disputa a saca cuja
seguinte já chegou ao leitor) melhorava a simulação, mas a revisão mostrou que
ela pode **trocar o código entre sacas**: a distância vai só até o início da
área de leitura, o leitor lê em qualquer ponto dela, e com a esteira parada o
tempo decorrido não diz onde a saca está. Recusar é mais seguro que trocar.

**O que continua dependendo da esteira:** como a ligação ainda é por horário,
os tempos precisam ser configurados por cliente, e com sacas coladas (5 cm) uma
parte das leituras ainda fica ambígua — o código no fundo de uma saca e o da
frente da seguinte passam pelo leitor quase juntos. Consultar o CLP mais rápido
**não** resolve isso.

**Proposta universal — ligar pela ordem, não pelo horário** (implementada na v1.0.285 no modo pulso, sem contador; ver acima). O leitor já é
disparado pelo sensor, e o Keyence manda um resultado por disparo (o código, ou
`ERROR` quando não lê). Então:

> a 1ª leitura pertence à 1ª passagem em aberto, a 2ª à 2ª, e assim por diante.

- **Sem velocidade, distância nem janela de tempo no software.** Muda a esteira,
  o software não muda.
- **Sacas coladas deixam de ser problema**, desde que o sensor separe uma saca
  da outra.
- O que passa a ser obrigação do CLP/leitor, e precisa ser garantido:
  1. **nenhuma passagem perdida** — uma passagem perdida desalinha as seguintes
     (o modo contador, seção 2.2, ajudaria, mas a v1.0.285 funciona no modo pulso);
  2. **um resultado do leitor por disparo**, inclusive `ERROR` na falha;
  3. a leitura de uma saca chegar antes da leitura da saca seguinte.
- O software mantém só um limite de segurança genérico (ex.: leitura sem
  passagem há vários segundos é descartada), não ligado à esteira.

**v1.0.285 — ligação pela ordem, sem tempo (padrão).** Nos carregamentos 148 e
149 (26/11/2026) as sacas passaram com 10 cm livres entre elas (~0,14 s a
0,7 m/s; ~1 s de uma passagem à seguinte) e o código chegou 0,9–1,7 s depois da
própria passagem: duas ou três passagens cabiam na janela e quase todas as
leituras foram recusadas como ambíguas (16 válidas de 136 no 148). A partir da
v1.0.285 o resultado do leitor (código ou `ERROR`) vai **na hora** para a
passagem **mais antiga do carregamento ainda sem resultado**, pela hora em que
o sensor viu cada saca. Não há distância, velocidade, tolerância nem janela na
ligação; a única condição é a saca ter passado pelo sensor antes do resultado.
Funciona no modo pulso do M2052, sem contador no CLP.

Tempos que continuam existindo, e por quê:

- **Prazo de segurança (~4,7 s)**: só fecha como SEM_LEITURA a passagem para a
  qual o leitor não mandou nada. Não pode ser zero: fechar antes do resultado
  chegar mandaria o código para a saca seguinte. O `ERROR` do leitor fecha a
  passagem na hora.
- **Espera da tela (até 3 s)**: só quando o código chega antes da passagem
  existir no Trace; nos carregamentos reais isso não aconteceu.
- **Antiduplicação do sensor (400 ms)**: não atrasa nada, descarta um segundo
  pulso da mesma saca; duas sacas reais a 0,7 m/s nunca ficam a menos de 400 ms.
- **Distância e velocidade**: não entram mais na ligação; seguem só para casar
  as fotos de falha do Keyence.

**Ligação pelo disparo (mesma versão).** Se o Keyence anexar ao resultado o
**tempo de leitura** (ms do disparo até a leitura, "Additional data → Read time"
do SR-X, com vírgula: `7898250782479,0420`, `ERROR,1000`), o Trace calcula a
hora do disparo (captura − tempo de leitura) e liga o resultado à passagem cujo
pulso M2052 tem o mesmo afastamento já medido no carregamento (mediana dos
últimos 5 vínculos, tabela `vinculos_disparo_leitor`, tolerância
`TRACE_SCANNER_TRIGGER_TOLERANCE_MS`, padrão 300 ms). Assim um resultado perdido
não desloca os seguintes: com A ok e o resultado de B perdido, o código de C vai
para C e B fecha como SEM_LEITURA. Os 3 primeiros resultados do carregamento, e
qualquer resultado sem o tempo de leitura, seguem a ordem. Se a passagem do
disparo ainda não chegou ao Trace, o resultado não é ligado a outra saca: a tela
espera a passagem.

Requisito sem o tempo de leitura: **um resultado do leitor por saca**. Um resultado que se perde (ex.: o
Wedge digitando em outra janela) ou uma passagem a mais desloca os códigos
seguintes de uma saca até a sequência ter uma pausa maior que o prazo de
segurança; a contagem por produto não muda, porque cada código continua
registrado. `TRACE_SCANNER_LINK_MODE=janela` volta à regra antiga sem nova versão.

**Histórico importante:** essa ligação pela ordem já foi implementada uma vez
(PR #97, 23/11/2026, "passagem pendente mais antiga") e **revertida no mesmo
dia** (PR #99, "restaura vínculo HID da v1.0.263"), sem o motivo registrado.
Ela **não foi reintroduzida**. Antes de voltar com ela, é preciso saber o que
falhou naquela vez e garantir os três requisitos acima — em especial o modo
contador no CLP.

## Modo "leitura antes do pulso" (`TRACE_SCANNER_LINK_MODE=leitura_antes_do_pulso`)

Para o CLP que, como na bancada de homologação desde 02/12/2026, dá o pulso do
**M2052 (~100–400 ms) só depois que a saca saiu da área de leitura**, quando o
leitor já respondeu com o código ou `ERROR`. O sensor da bancada conta no fim
da saca; o pulso vem ~0,4 s depois. A ordem é sempre **resultado primeiro,
pulso depois**; o atraso é ajustado no CLP, não no Trace.

Regras desse modo (o padrão continua `sequencial`; nada muda sem a chave):

- Cada pulso M2052 conta uma saca e recebe o resultado (código ou `ERROR`)
  **mais antigo ainda pendente que foi capturado antes do início do pulso**.
- Passagem com pulso **anterior** à captura nunca recebe aquele resultado: é de
  uma saca que saiu sem resultado e o prazo de segurança a fecha como
  `SEM_LEITURA`, com pedido de foto como hoje.
- Sem distância, velocidade, janela nem calibração do disparo. O tempo de
  leitura do Keyence (`código,0420`) continua aceito e não muda o vínculo.
- Enquanto o pulso não chega, a tela espera; nesse modo o servidor informa
  `association_wait_ms` = prazo de segurança + 3 s (em vez de 3 s), para cobrir
  a saca inteira passando. Se o pulso não vier nesse tempo, a leitura entra em
  "Leituras sem passagem".
- O CLP dá o pulso junto com o resultado e o Wedge entrega o código 10–25 ms
  depois (medido na bancada em 02/12/2026): um pulso que começou até
  `TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS` (padrão 150 ms, 0–1000) ANTES da
  captura ainda recebe o código. Mantenha abaixo do intervalo entre duas sacas.
- Duas leituras antes de um pulso (sacas coladas) são ligadas na ordem: o 1º
  pulso fica com a 1ª leitura, o 2º com a 2ª.
- Um pulso que chega depois do prazo de segurança, contado da captura, não
  recebe mais aquele resultado.
- `ERROR` continua sendo falha de leitura, não produto.
- Parada na meta: como o pulso só vem depois da leitura, a última saca já passou
  pelo leitor; use `TRACE_GOAL_STOP_DELAY_MS=0` nesse modo para parar na hora.

Limitação conhecida: se o resultado de uma saca se perder e o pulso dela chegar
depois da captura da saca seguinte, o código da seguinte vai para o pulso da
anterior (desloca uma saca), como no modo sequencial. A contagem por produto não
muda, porque cada código continua registrado.

## Código válido prevalece sobre ERROR na mesma saca (`TRACE_SCANNER_VALID_REPLACES_ERROR`)

Na bancada o leitor às vezes redispara na mesma saca: manda `ERROR` e, poucas
centenas de ms depois, o código (ou o código e depois `ERROR`). O primeiro
resultado fechava a passagem e o código válido virava "leitura sem passagem".
Com `TRACE_SCANNER_VALID_REPLACES_ERROR=1` (padrão; `0` desliga), nos modos
`sequencial` e `leitura_antes_do_pulso` (o modo `janela` não muda), um código
válido **troca o ERROR pelo código na mesma leitura** quando, todas juntas:

1. o código não encontrou passagem em aberto (nenhuma passagem candidata);
2. a passagem **mais recente** do carregamento/Dala (pela hora do sensor) tem a
   leitura `SEM_LEITURA` gravada por um `ERROR` do leitor — não pelo prazo de
   segurança (`FINALIZE_EXPIRED`). As duas ficam iguais em `leituras`; a
   diferença está no `LEITURA_REGISTRADA` de `logs_auditoria`: o ERROR grava
   `"no_read": true` e o prazo grava `"source": "sensor_timeout"`;
3. nenhuma passagem mais nova entrou no sensor depois dela (é a mais recente);
4. o código chegou dentro do prazo de segurança daquela passagem
   (`no_read_deadline_ms` + 3 s contados da detecção) e a passagem é a que a
   regra do próprio modo daria ao código se ela estivesse em aberto: no
   `sequencial` o código não pode ser anterior ao início do pulso; no
   `leitura_antes_do_pulso` o pulso não pode ter começado mais que
   `TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS` antes da captura (senão o
   código é da saca seguinte, cujo pulso ainda não chegou, e espera por ele);
5. o código, classificado pela mesma regra de uma leitura normal (catálogo,
   romaneio, cota), resulta em `VALIDO` ou `PRODUTO_INCORRETO`. Código que daria
   `SEM_LEITURA` segue o caminho de antes.

A troca mantém o id da leitura e a passagem, grava código, produto, resultado e
`conta_na_meta` como uma leitura normal (contador de válidas, parada e
ocorrência de produto incorreto incluídos), registra o evento
`LEITURA_ERRO_SUBSTITUIDA` ("ERROR substituído por código válido") — não um
segundo `LEITURA_REGISTRADA` — e tira o alarme do ERROR sem apagar histórico: a
solicitação de foto `SEM_LEITURA` vira `DESCARTADA`, mesmo já capturada (a foto
fica no arquivo, mas não entra no relatório; no `PRODUTO_INCORRETO` ela vira foto
de produto incorreto) e a ocorrência
`FALHA_SEM_LEITURA` daquele ERROR passa a `LEITURA_ERRO_SUBSTITUIDA` com a nota.
A central recebe o evento e aplica a mesma troca na leitura da passagem.

Continua igual:

- o mesmo código lido duas vezes na mesma saca não conta de novo (a 2ª leitura
  não acha passagem em aberto e vira "leitura sem passagem");
- `ERROR` depois do código da mesma saca nunca sobrescreve o código;
- o mesmo código em duas sacas seguidas são duas sacas (cada uma tem a própria
  passagem);
- código que chega antes da passagem ser registrada continua esperando por ela
  na tela.

Limitação: se a saca seguinte já entrou no sensor quando o código atrasado do
redisparo chega, a troca não acontece (condições 1 e 3) e vale a regra normal
da fila: o código vai para a passagem em aberto, como antes desta chave. Uma foto que já foi capturada para o ERROR permanece arquivada.

### Regra do pulso (02/12/2026, pedido do Thiago: "recebe o pulso, apaga e espera o outro, sem tempo")

No modo `leitura_antes_do_pulso`:

- Cada resultado do leitor (código ou `ERROR`) pertence ao **primeiro pulso M2052
  depois da captura**. Sem pulso ainda, a tela espera.
- O pulso que recebe o primeiro resultado **fecha a saca** (conta 1). Os demais
  resultados da mesma saca (ERROR repetido, código repetido, ERROR depois do
  código) são **absorvidos** por ela: não contam e não viram "leitura sem
  passagem". Um código válido ainda **substitui o ERROR** dessa saca.
- **Pulso extra**: pulso que nenhum resultado reclamou (ex.: 2 ou 3 pulsos por
  saca). Fica registrado (`PULSO_EXTRA_IGNORADO`, leitura com `conta_na_meta = 0`),
  **não conta**, não vira falha e não pede foto.
- `TRACE_SCANNER_PULSE_BEFORE_READ_TOLERANCE_MS` tem padrão **150 ms**. Não é um
  tempo de espera: o software não aguarda nada por causa dele. Só cobre a diferença
  de relógio entre a tela (Wedge) e o CLP/Node-RED — na bancada o código chegou
  10–25 ms depois do início do pulso, e com 0 esse código ia para o pulso seguinte
  (o da saca de trás, se a saca só teve um pulso). `0` volta à regra estrita.
- **Pulso extra e meta:** pulso ainda sem resultado não conta na meta nem ocupa
  posição para excesso; a meta, a parada e o excesso são avaliados quando o
  resultado do leitor se liga ao pulso.
- **Requisito/limitação:** a leitura da saca seguinte precisa acontecer **depois**
  do pulso da saca anterior. Se o CLP atrasar o pulso a ponto de a próxima saca
  ser lida antes dele, o código dessa próxima saca é absorvido pela anterior.
- Enquanto o pulso extra não é fechado pelo prazo de segurança, a tela pode
  mostrar a saca a mais por alguns segundos; o total final fica certo.

## Modo `leitor` (PDV de mercado)

Pedido do Thiago em 02/12/2026: o Trace funciona como o caixa de um mercado.
Ligue com `TRACE_SCANNER_LINK_MODE=leitor`.

- Cada resultado do leitor é uma saca, na hora, sem esperar pulso e sem tempo
  no software: código lido soma 1 com o produto (VALIDO ou PRODUTO_INCORRETO);
  `ERROR` soma 1 como `SEM_LEITURA`, com foto e ocorrência.
- A meta, a parada no fim e o excesso usam essas sacas. A parada da meta é
  entregue ao CLP na hora (sem `TRACE_GOAL_STOP_DELAY_MS`): a saca N já foi lida.
- O pulso M2052 é só conferência: não entra em `eventos_sensor`, fica em
  `pulsos_conferencia` (migração 087). Não conta, não aparece no visor, não vira
  falha nem pede foto, não limita a janela de foto do arquivo Keyence e não vai
  para o Central. O relatório de auditoria mostra a linha
  "Pulsos do CLP (conferência): X · Sacas do leitor: Y".
- O resultado decide pela hora da captura, não pelo estado atual da carga:
  - carga `PAUSADO` com a parada ainda não confirmada pelo CLP (meta ou produto
    incorreto pedidos, esteira andando) ou `FINALIZANDO`: a saca passou e é
    registrada. Depois da meta ela fica como excesso (fora da meta, com aviso na
    tela para retirar a saca); a esteira é parada na hora se ainda estiver
    andando;
  - captura dentro de uma pausa já confirmada pelo CLP, ou depois do fim da
    carga: vai para "Leituras sem passagem" (`ESTEIRA_PARADA`) e não conta.
- Falha de rede, timeout, 5xx ou 429 esgotado não perdem a leitura: a tela a
  guarda na fila offline do navegador (IndexedDB) e reenvia com o mesmo
  `X-Trace-Offline-ID` (o servidor deduplica). O keyence-worker (TCP) envia
  direto, sem esperar pulso, e usa a fila em disco dele.
- **Requisito:** o leitor precisa mandar **um resultado por saca** (sem
  repique). ERROR seguido de código para o mesmo saco conta 2.
