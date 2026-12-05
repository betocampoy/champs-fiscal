<?php

namespace BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto;

/**
 * Dados do DACTE (Documento Auxiliar do CT-e, modelo 57, leiaute 4.00) extraídos do XML
 * autorizado (cteProc). Textos já vêm formatados; valores monetários vêm como float|null
 * (null = campo ausente no XML, exibido como "-").
 */
final class DacteData
{
    /**
     * @param DacteComponentData[]   $components
     * @param DacteQuantityData[]    $quantities
     * @param DacteDocumentData[]    $documents
     * @param array<int, array{field: string, text: string}> $contributorObservations ObsCont
     */
    public function __construct(
        // Identificação
        public readonly string $accessKey,
        public readonly bool $production,
        public readonly ?string $model,
        public readonly ?string $series,
        public readonly ?string $number,
        public readonly ?string $issuedAt,            // d/m/Y H:i:s
        public readonly ?string $cfop,
        public readonly ?string $operationNature,
        public readonly ?string $cteType,             // Normal, Complemento de valores, Substituto
        public readonly ?string $serviceType,         // Normal, Subcontratação, Redespacho...
        public readonly ?string $modal,               // Rodoviário...
        public readonly ?string $emissionType,        // Normal, contingência...
        public readonly ?string $protocol,            // nProt - d/m/Y H:i:s
        public readonly ?string $startLocation,       // município - UF de início
        public readonly ?string $endLocation,         // município - UF de término
        public readonly ?string $referencedKey,       // CT-e complementado/substituído (formatado)

        // Partes
        public readonly DactePartyData $issuer,
        public readonly ?DactePartyData $sender,
        public readonly ?DactePartyData $shipper,     // expedidor
        public readonly ?DactePartyData $receiver,    // recebedor
        public readonly ?DactePartyData $recipient,   // destinatário
        public readonly ?DactePartyData $taker,       // tomador do serviço (resolvido)
        public readonly ?string $takerRole,           // Remetente, Expedidor, Recebedor, Destinatário, Outros

        // Carga
        public readonly ?string $predominantProduct,
        public readonly ?string $otherCharacteristics,
        public readonly ?float $cargoValue,
        public readonly array $quantities,

        // Prestação
        public readonly array $components,
        public readonly ?float $totalValue,
        public readonly ?float $receivableValue,

        // Imposto
        public readonly ?string $taxSituation,        // CST + descrição
        public readonly ?float $taxBase,
        public readonly ?float $taxRate,
        public readonly ?float $taxValue,
        public readonly ?float $taxBaseReduction,
        public readonly ?float $taxStValue,
        public readonly ?float $approxTaxes,          // vTotTrib

        // Documentos e observações
        public readonly array $documents,
        public readonly ?string $observations,        // xObs
        public readonly array $contributorObservations,
        public readonly ?string $fiscalObservations,  // infAdFisco + ObsFisco
        public readonly ?string $rntrc,               // modal rodoviário
        public readonly ?string $deliveryDate,        // d/m/Y (compl/Entrega, data programada)

        // Código de barras (PNG base64) e QR Code (PNG base64 + conteúdo)
        public readonly ?string $barcodeBase64,
        public readonly ?string $qrCodeUrl,
        public readonly ?string $qrCodeBase64,
    ) {
    }

    public function getFormattedAccessKey(): string
    {
        return trim(chunk_split($this->accessKey, 4, ' '));
    }
}
