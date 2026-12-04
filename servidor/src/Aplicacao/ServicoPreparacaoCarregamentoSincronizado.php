<?php

declare(strict_types=1);

namespace App\Aplicacao;

use App\Persistencia\RepositorioCarregamentosEventos;
use App\Persistencia\RepositorioDalasEventos;
use App\Persistencia\RepositorioItensRomaneioSincronizacao;
use App\Persistencia\RepositorioProdutosEventos;
use App\Persistencia\RepositorioRomaneiosEventos;
use RuntimeException;

final class ServicoPreparacaoCarregamentoSincronizado
{
    public function __construct(
        private readonly RepositorioCarregamentosEventos $carregamentos,
        private readonly RepositorioDalasEventos $dalas,
        private readonly RepositorioRomaneiosEventos $romaneios,
        private readonly RepositorioItensRomaneioSincronizacao $itensRomaneio,
        private readonly RepositorioProdutosEventos $produtos,
    ) {
    }

    /**
     * @param array<string,mixed> $data
     * @return array{id:int,manifest_id:int,truck_id:int,equipment_id:int}
     * @throws RuntimeException quando um identificador, vínculo ou estado é inválido
     */
    public function preparar(
        int $companyId,
        int $installationId,
        ?int $installationEquipmentId,
        string $assignedEquipmentCode,
        int $sourceLoadingId,
        array $data,
    ): array {
        $knownRemoteLoadingId = filter_var($data["remote_carregamento_id"] ?? null, FILTER_VALIDATE_INT);
        $knownRemoteLoadingId = $knownRemoteLoadingId !== false && $knownRemoteLoadingId !== null && $knownRemoteLoadingId > 0
            ? (int) $knownRemoteLoadingId : null;
        $sourceLoadingId = filter_var($data["source_carregamento_id"] ?? $sourceLoadingId, FILTER_VALIDATE_INT);
        $sourceLoadingId = $sourceLoadingId !== false && $sourceLoadingId !== null && $sourceLoadingId > 0
            ? (int) $sourceLoadingId : 0;
        if ($sourceLoadingId < 1) {
            throw new RuntimeException("Identificador do carregamento recebido pela sincronização é inválido.");
        }

        $manifestData = is_array($data["romaneio"] ?? null) ? $data["romaneio"] : $data;
        $manifest = $this->romaneios->salvarRomaneio(
            $companyId,
            (int) ($data["source_romaneio_id"] ?? ($data["romaneio_id"] ?? 0)),
            $manifestData,
        );
        $truckData = is_array($data["truck"] ?? null) ? $data["truck"] : $data;
        // [romaneios] Romaneio reatribuído a outro PC: a cópia antiga deste PC
        // só localiza o caminhão, sem sobrescrever placa/motorista do central.
        $truck = !empty($manifest["locked"])
            ? ($this->romaneios->localizarCaminhaoExistente((int) $manifest["id"], $truckData)
                ?? $this->romaneios->salvarCaminhao((int) $manifest["id"], $truckData))
            : $this->romaneios->salvarCaminhao((int) $manifest["id"], $truckData);
        $equipmentId = $this->dalas->obterIdDalaVinculada(
            $companyId,
            $installationEquipmentId,
            $assignedEquipmentCode,
            $data,
        );
        $state = strtoupper(trim((string) ($data["state"] ?? "PREPARANDO")));
        $allowedStates = ["AGUARDANDO", "PREPARANDO", "CARREGANDO", "PAUSADO", "FINALIZANDO", "EMERGENCIA", "FINALIZADO"];
        if (!in_array($state, $allowedStates, true)) {
            throw new RuntimeException("Estado de carregamento recebido pela sincronização é inválido.");
        }

        $loadingId = $knownRemoteLoadingId === null
            ? null
            : $this->carregamentos->localizarPorIdRemoto($companyId, $knownRemoteLoadingId, $equipmentId);
        if ($loadingId === null) {
            $loadingId = $this->carregamentos->localizarPorOrigem($companyId, $installationId, $sourceLoadingId);
        }
        // [romaneios] Reenvio atrasado não reabre um carregamento que o central
        // já encerrou (ou recusou por conflito, abaixo).
        $conflict = false;
        $ignoredReason = null;
        $alreadyFinished = $loadingId !== null
            && $this->carregamentos->obterEstado($companyId, $loadingId) === "FINALIZADO";
        if ($alreadyFinished) {
            $state = "FINALIZADO";
        } elseif ($state !== "FINALIZADO" && !empty($manifest["locked"])
            && in_array($this->romaneios->obterStatusRomaneio($companyId, (int) $manifest["id"]), ["FINALIZADO", "CANCELADO"], true)
        ) {
            // [romaneios] Romaneio reatribuído a outro PC e já encerrado lá: a
            // cópia antiga deste PC não abre uma segunda carga sobre ele.
            $state = "FINALIZADO";
            $conflict = true;
            $ignoredReason = "ROMANEIO_REATRIBUIDO_JA_ENCERRADO";
        } elseif ($state !== "FINALIZADO"
            && $this->carregamentos->localizarOutroAtivoDoCaminhao($companyId, (int) $manifest["id"], (int) $truck["id"], $loadingId) !== null
        ) {
            // O mesmo romaneio/caminhão já está em operação em outra Dala. O
            // carregamento deste PC fica registrado, mas encerrado: sai do
            // instantâneo deste PC, que o finaliza por ausência, e o lote segue.
            $state = "FINALIZADO";
            $conflict = true;
            $ignoredReason = "CAMINHAO_JA_EM_CARREGAMENTO_EM_OUTRA_DALA";
        }
        $loadingId = $this->carregamentos->salvar([
            "source_id" => $sourceLoadingId,
            "installation_id" => $installationId,
            "equipment_id" => $equipmentId,
            "manifest_id" => (int) $manifest["id"],
            "truck_id" => (int) $truck["id"],
            "state" => $state,
            // started_at nulo significa carregamento ainda não iniciado e precisa chegar
            // nulo ao banco: a coluna aceita NULL e desvincularDala() a zera de propósito.
            // Fabricar "agora" aqui fazia o Início do relatório de auditoria avançar a
            // cada polling, porque a sincronização reescreve a coluna em todo ciclo.
            "started_at" => isset($data["started_at"]) && $data["started_at"] !== ""
                ? (string) $data["started_at"]
                : null,
            "company_id" => $companyId,
        ], $loadingId);

        if ($conflict) {
            $this->carregamentos->registrarConflito(
                $companyId,
                $loadingId,
                $ignoredReason === "ROMANEIO_REATRIBUIDO_JA_ENCERRADO"
                    ? "RECUSADO: ROMANEIO REATRIBUÍDO A OUTRA DALA E JÁ ENCERRADO"
                    : "RECUSADO: CAMINHÃO JÁ EM CARREGAMENTO EM OUTRA DALA",
            );
        } else {
            // [romaneios] Romaneio reatribuído a outro PC: os itens são do central.
            if (empty($manifest["locked"]) && isset($data["items"]) && is_array($data["items"]) && $data["items"] !== []) {
                $this->itensRomaneio->substituirItens(
                    $companyId,
                    (int) $manifest["id"],
                    (int) $truck["id"],
                    $data["items"],
                    [$this->produtos, "salvarVarios"],
                );
            }
            if (!$alreadyFinished) {
                // Encerrado no central: o status do romaneio já foi decidido lá.
                $this->romaneios->sincronizarStatusCarregamento($companyId, $loadingId, $state);
            }
        }

        return [
            "id" => $loadingId,
            "manifest_id" => (int) $manifest["id"],
            "truck_id" => (int) $truck["id"],
            "equipment_id" => $equipmentId,
            "conflict" => $conflict,
            "ignored_reason" => $ignoredReason,
        ];
    }
}
