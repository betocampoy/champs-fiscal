<?php

namespace BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto;

/**
 * Documento originário (infDoc): NF-e (chave), NF modelo 1/1A (série/número) ou outros.
 */
final class DacteDocumentData
{
    public function __construct(
        public readonly string $type,               // NF-e, NF, Declaração, Outros...
        public readonly ?string $issuerDocument,    // CNPJ/CPF do emitente do documento (quando há)
        public readonly ?string $identification,    // chave formatada, ou série/número
        public readonly ?string $issuedAt,          // d/m/Y
        public readonly ?float $value,
    ) {
    }
}
