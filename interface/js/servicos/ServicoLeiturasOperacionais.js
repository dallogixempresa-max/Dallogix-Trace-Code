export class ServicoLeiturasOperacionais {
  constructor({
    api,
    state,
    jsonHeaders,
    jsonResponse,
    requestWithOfflineQueue,
    nextPendingReadingsRequestId,
    getPendingReadingsRequestId,
    loadActiveLoading,
    loadPendingReadings,
    onScannerRefreshError = () => {},
    createEventId = () => globalThis.crypto?.randomUUID?.() || "",
    guardarOperacaoOffline = null,
    agendarEnvioPendencias = () => {},
    temLeiturasNaFila = async () => false,
  }) {
    this.api = api;
    this.state = state;
    this.jsonHeaders = jsonHeaders;
    this.jsonResponse = jsonResponse;
    this.requestWithOfflineQueue = requestWithOfflineQueue;
    this.nextPendingReadingsRequestId = nextPendingReadingsRequestId;
    this.getPendingReadingsRequestId = getPendingReadingsRequestId;
    this.loadActiveLoading = loadActiveLoading;
    this.reloadPendingReadings = loadPendingReadings;
    this.createEventId = createEventId;
    this.onScannerRefreshError = onScannerRefreshError;
    this.guardarOperacaoOffline = guardarOperacaoOffline;
    this.agendarEnvioPendencias = agendarEnvioPendencias;
    this.temLeiturasNaFila = temLeiturasNaFila;
  }

  async loadPendingReadings(page = this.state.pendingReadingsPage) {
    const requestId = this.nextPendingReadingsRequestId();
    if (!this.state.loadingId) {
      this.state.pendingReadings = [];
      this.state.pendingReadingsPage = 1;
      this.state.pendingReadingsPages = 1;
      this.state.pendingReadingsTotal = 0;
      this.state.pendingReadingsLoadingId = null;
      return [];
    }
    const loadingId = Number(this.state.loadingId);
    const requestedPage = this.state.pendingReadingsLoadingId === loadingId ? page : 1;
    const response = await this.api.fetch(
      `/api/leituras.php?carregamento_id=${encodeURIComponent(loadingId)}&page=${encodeURIComponent(requestedPage)}`,
    );
    const result = await this.jsonResponse(response, "Não foi possível carregar leituras pendentes.");
    if (requestId !== this.getPendingReadingsRequestId() || Number(this.state.loadingId) !== loadingId) {
      return this.state.pendingReadings;
    }
    this.state.pendingReadings = result.data || [];
    this.state.pendingReadingsPage = Number(result.pagination?.page) || 1;
    this.state.pendingReadingsPages = Number(result.pagination?.pages) || 1;
    this.state.pendingReadingsTotal = Number(result.pagination?.total) || this.state.pendingReadings.length;
    this.state.pendingReadingsLoadingId = loadingId;
    return this.state.pendingReadings;
  }

  async registerScannerReading(rawBarcode, scannerReceivedAtEpochMs = Date.now(), cargaDaCaptura = null) {
    // Modo leitor (PDV): o resultado do leitor é a saca e não há pulso que a
    // conte depois. A tela já aceitou a captura (operação ativa na hora da
    // leitura); ela vai para a carga da captura mesmo que o estado ou a carga da
    // tela mudem antes do envio. O servidor decide pela hora da captura (conta,
    // excesso ou "Leituras sem passagem"), então nada é descartado aqui.
    const modoLeitor = this.state.scannerLinkMode === "leitor";
    const loadingId = (modoLeitor && Number(cargaDaCaptura)) || Number(this.state.loadingId) || 0;
    if (!loadingId || (!modoLeitor && !["CARREGANDO", "FINALIZANDO", "PAUSADO"].includes(this.state.operationalState))) {
      throw new Error("Não há carregamento ativo para associar a leitura do leitor.");
    }

    const barcode = String(rawBarcode || "").trim();
    if (!barcode || barcode.length > 128 || /[\x00-\x1F\x7F]/.test(barcode)) {
      throw new Error("O leitor enviou um código de barras inválido.");
    }
    const offlineEventId = String(this.createEventId() || "");
    if (!/^[a-f0-9-]{16,36}$/i.test(offlineEventId)) {
      throw new Error("Não foi possível identificar esta leitura automática.");
    }

    const receivedAt = Number(scannerReceivedAtEpochMs) || Date.now();
    const body = JSON.stringify({
      carregamento_id: loadingId,
      barcode,
      scanner_received_at_epoch_ms: receivedAt,
    });
    // Falha de rede, timeout, 5xx, 429 esgotado e sessão/CSRF vencidos (401/419)
    // não podem perder a leitura: ela vai para a fila offline durável
    // (IndexedDB) com o MESMO X-Trace-Offline-ID do primeiro envio; o servidor
    // deduplica o reenvio.
    const leitorConta = modoLeitor && typeof this.guardarOperacaoOffline === "function";
    const guardarNaFila = async (motivo, { enviarAgora = false } = {}) => {
      const offlineId = await this.guardarOperacaoOffline({
        url: "/api/leituras.php",
        method: "POST",
        body,
        eventId: offlineEventId,
      });
      // Atrás de outras leituras: a fila é enviada na hora, em ordem, para a
      // saca da meta não esperar o próximo ciclo de reenvio (parada atrasada).
      this.agendarEnvioPendencias({ imediato: enviarAgora });
      return {
        queued: true,
        offline_id: offlineId,
        offline_event_id: offlineEventId,
        barcode,
        motivo,
      };
    };
    // Já há leitura esperando na fila: esta vai atrás, para manter a ordem das sacas.
    if (leitorConta && await this.temLeiturasNaFila().catch(() => false)) {
      return guardarNaFila("fila com leituras pendentes", { enviarAgora: true });
    }
    // A passagem pode chegar ao servidor até ~1,5 s depois da detecção quando
    // um deadlock faz o Node-RED reenviá-la. Espere até 3 s contados da
    // captura, não do início do envio: uma captura que ficou na fila atrás de
    // outra tenta por no máximo 200 ms e libera a fila, sem atrasar as
    // leituras seguintes. O servidor associa pelo horário da captura.
    const startedAt = Date.now();
    let associationDeadline = Math.max(startedAt + 200, Math.min(receivedAt, startedAt) + 3000);
    let associationWaitApplied = false;
    let transientRetryCount = 0;
    let rateLimitedRetryCount = 0;
    while (leitorConta || Number(this.state.loadingId) === loadingId) {
      let response;
      try {
        response = await this.api.fetch("/api/leituras.php", {
          method: "POST",
          headers: {
            ...this.jsonHeaders(),
            "X-Trace-Offline-ID": offlineEventId,
          },
          body,
        });
      } catch (error) {
        if (leitorConta) return guardarNaFila(error?.message || "sem resposta do servidor");
        throw error;
      }

      if (response.status === 409) {
        const body = await response.clone().json().catch(() => ({}));
        const waitingForPassage = body.error === "Leitura aguardando o evento de passagem do sensor M2052.";
        // No modo "leitura antes do pulso" o M2052 só chega depois que a saca
        // sai da área de leitura; o servidor informa quanto esperar.
        const serverWaitMs = Number(body.association_wait_ms);
        if (waitingForPassage && !associationWaitApplied && Number.isFinite(serverWaitMs) && serverWaitMs > 3000) {
          associationWaitApplied = true;
          associationDeadline = Math.max(associationDeadline, Math.min(receivedAt, startedAt) + Math.min(serverWaitMs, 15000));
        }
        if (waitingForPassage && Date.now() < associationDeadline) {
          // 250 ms: com várias leituras na fila (enxurrada de ERROR) 100 ms
          // estourava o limite de 10 requisições/s do nginx (429).
          await new Promise((resolve) => setTimeout(resolve, 250));
          continue;
        }
      }

      // 429 do nginx (limite de requisições) não é resposta do Trace: espere e
      // tente de novo com o mesmo identificador, sem perder a leitura.
      if (response.status === 429 && rateLimitedRetryCount < 20) {
        rateLimitedRetryCount++;
        const retryAfterSeconds = Number(response.headers?.get?.("Retry-After"));
        const waitMs = Number.isFinite(retryAfterSeconds) && retryAfterSeconds > 0
          ? Math.min(retryAfterSeconds * 1000, 2000)
          : Math.min(250 * rateLimitedRetryCount, 1000);
        await new Promise((resolve) => setTimeout(resolve, waitMs));
        continue;
      }

      // A janela de associação só limita espera por um evento M2052 ainda não
      // recebido. Deadlock/lock timeout é outra espera: a transação foi revertida
      // e o mesmo identificador idempotente pode ser repetido mesmo após a janela de associação,
      // enquanto o finalizador ainda não tiver registrado SEM_LEITURA.
      if (response.status === 503 && transientRetryCount < 2) {
        const body = await response.clone().json().catch(() => ({}));
        if (body.retryable === true) {
          transientRetryCount++;
          await new Promise((resolve) => setTimeout(resolve, 75 * transientRetryCount));
          continue;
        }
      }

      if (leitorConta && (response.status >= 500 || [401, 408, 419, 429].includes(response.status))) {
        return guardarNaFila(`HTTP ${response.status}`);
      }
      const result = await this.jsonResponse(response, "Não foi possível registrar a leitura do leitor.");
      if (Number(this.state.loadingId) === loadingId) {
        try {
          await this.loadActiveLoading(loadingId, { onlyIfCurrent: true });
        } catch (error) {
          this.onScannerRefreshError(error);
        }
      }
      return result.data;
    }
    // Outros modos: a carga trocou durante as novas tentativas. (No modo leitor
    // o envio segue para a carga da captura e não sai do laço por aqui.)
    return null;
  }

  /**
   * Guarda no servidor o resultado do leitor que não foi ligado a nenhuma
   * passagem (sem passagem, esteira parada ou captura descartada pela tela),
   * para que ele apareça no relatório de auditoria e não só no contador.
   */
  async registrarLeituraSemPassagem(loadingId, barcode, capturedAtEpochMs, motivo, { noRead = false } = {}) {
    const id = Number(loadingId) || 0;
    if (!id) return null;
    const offlineEventId = String(this.createEventId() || "");
    const response = await this.api.fetch("/api/leituras_sem_passagem.php", {
      method: "POST",
      headers: {
        ...this.jsonHeaders(),
        ...(/^[a-f0-9-]{16,36}$/i.test(offlineEventId) ? { "X-Trace-Offline-ID": offlineEventId } : {}),
      },
      body: JSON.stringify({
        carregamento_id: id,
        barcode: noRead ? "" : String(barcode || "").trim(),
        no_read: Boolean(noRead),
        motivo,
        scanner_received_at_epoch_ms: Number(capturedAtEpochMs) || Date.now(),
      }),
    });
    return this.jsonResponse(response, "Não foi possível registrar a leitura sem passagem.");
  }

  async confirmStopRemoval(loadingId = this.state.loadingId) {
    const id = Number(loadingId) || 0;
    if (!id) throw new Error("Nenhum carregamento selecionado.");
    const response = await this.api.fetch("/api/confirmar_remocao.php", {
      method: "POST",
      headers: this.jsonHeaders(),
      body: JSON.stringify({ carregamento_id: id, confirmar_remocao: true }),
    });
    const result = await this.jsonResponse(response, "Não foi possível registrar a confirmação de segurança.");
    await this.loadActiveLoading(id);
    return result.data;
  }

  async registerReturn(readingId, reason) {
    const response = await this.requestWithOfflineQueue("/api/retornos.php", {
      method: "POST",
      headers: this.jsonHeaders(),
      body: JSON.stringify({
        carregamento_id: this.state.loadingId,
        leitura_id: readingId,
        reason,
      }),
    });
    const result = await this.jsonResponse(response, "Não foi possível registrar o retorno.");
    if (result.data?.queued) return result.data;
    await this.loadActiveLoading(this.state.loadingId);
    return result.data;
  }
}
