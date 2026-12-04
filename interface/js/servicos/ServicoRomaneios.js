export class ServicoRomaneios {
  constructor({ api, state, jsonHeaders, jsonResponse, getCsrfToken, setManifestRows }) {
    this.api = api;
    this.state = state;
    this.jsonHeaders = jsonHeaders;
    this.jsonResponse = jsonResponse;
    this.getCsrfToken = getCsrfToken;
    this.setManifestRows = setManifestRows;
    this.manifestsRequestId = 0;
  }

  async loadManifests() {
    const params = new URLSearchParams();
    Object.entries(this.state.manifestFilters || {}).forEach(([key, value]) => {
      if (value) params.set(key, value);
    });
    const page = Math.max(1, Number(this.state.manifestPage) || 1);
    params.set("page", String(page));
    params.set("per_page", "50");

    // Guarda por requestId: se o usuário trocar filtro/página antes desta
    // resposta voltar, uma resposta mais antiga não pode sobrescrever a
    // lista/paginação já atualizada por uma chamada mais recente.
    const requestId = ++this.manifestsRequestId;
    // [romaneios] PCs da empresa para o filtro por Dala/PC (uma vez; no PC
    // industrial a lista vem vazia ou é negada e o filtro não aparece).
    if (!this.installationsRequested && ["ADMIN_EMPRESA", "SUPERVISOR"].includes(this.state.userRole)) {
      this.installationsRequested = true;
      await this.loadInstallations().catch(() => {
        this.state.installations = [];
      });
    }
    const query = params.toString();
    const response = await this.api.fetch(
      `/api/romaneios.php${query ? `?${query}` : ""}`,
    );
    const respostaRomaneios = await this.jsonResponse(
      response,
      "Não foi possível carregar os romaneios.",
    );
    if (requestId !== this.manifestsRequestId) return;
    const romaneiosDaPagina = respostaRomaneios.data || [];
    this.setManifestRows(romaneiosDaPagina);
    this.state.manifestMeta = respostaRomaneios.meta || {
      page,
      per_page: 50,
      total: romaneiosDaPagina.length,
      pages: romaneiosDaPagina.length ? 1 : 0,
    };
  }

  async applyFilters(raw) {
    this.state.manifestPage = 1;
    this.state.manifestFilters = {
      date_from: String(raw.date_from || "").trim(),
      date_to: String(raw.date_to || "").trim(),
      number: String(raw.number || "").trim(),
      expedidor: String(raw.expedidor || "").trim(),
      status: String(raw.status || "").trim(),
      installation_id: String(raw.installation_id || "").trim(),
    };
    await this.loadManifests();
  }

  async clearFilters() {
    this.state.manifestPage = 1;
    this.state.manifestFilters = {
      date_from: "",
      date_to: "",
      number: "",
      expedidor: "",
      status: "",
      installation_id: "",
    };
    await this.loadManifests();
  }

  async setPage(page) {
    const pages = Math.max(1, Number(this.state.manifestMeta?.pages) || 1);
    this.state.manifestPage = Math.min(pages, Math.max(1, Number(page) || 1));
    await this.loadManifests();
  }

  async loadManifest(id) {
    const response = await this.api.fetch(`/api/romaneios.php?id=${encodeURIComponent(String(id))}`);
    const respostaRomaneio = await this.jsonResponse(response, "Romaneio não encontrado.");
    this.state.manifestDetail = respostaRomaneio.data;
  }

  async loadInstallations() {
    const response = await this.api.fetch("/api/instalacoes_industriais.php?limit=50");
    const data = await this.jsonResponse(response, "Não foi possível carregar as instalações.");
    // A API devolve {installations, equipment_options}; a lista é installations.
    const payload = data?.data;
    this.state.installations = Array.isArray(payload)
      ? payload
      : (Array.isArray(payload?.installations) ? payload.installations : []);
    return this.state.installations;
  }

  async createManifest(payload) {
    const response = await this.api.fetch("/api/romaneios.php", {
      method: "POST",
      headers: this.jsonHeaders(),
      body: JSON.stringify(payload),
    });
    return (await this.jsonResponse(response, "Não foi possível salvar o romaneio.")).data;
  }

  async updateManifest(payload) {
    const response = await this.api.fetch("/api/romaneios.php", {
      method: "PATCH",
      headers: this.jsonHeaders(),
      body: JSON.stringify({ action: "update", ...payload }),
    });
    const respostaAtualizacao = await this.jsonResponse(
      response,
      "Não foi possível atualizar o romaneio.",
    );
    await this.loadManifests();
    return respostaAtualizacao.data;
  }

  async finishManifest(id) {
    const response = await this.api.fetch("/api/romaneios.php", {
      method: "PATCH",
      headers: this.jsonHeaders(),
      body: JSON.stringify({ action: "finish", romaneio_id: Number(id) }),
    });
    const result = await this.jsonResponse(response, "Não foi possível encerrar o romaneio.");
    await this.loadManifest(Number(id));
    await this.loadManifests();
    return result.data;
  }

  async importPdf(formData) {
    const csrfToken = this.getCsrfToken();
    const response = await this.api.fetch("/api/importar_pdf.php", {
      method: "POST",
      headers: csrfToken ? { "X-CSRF-Token": csrfToken } : {},
      body: formData,
    });
    const respostaPdf = await this.jsonResponse(response, "Falha ao importar o PDF.");
    return respostaPdf.data;
  }
}
