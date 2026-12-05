<?php

namespace BetoCampoy\Champs\Fiscal\Cte\Dacte\Dto;

/** Quantidade da carga (infCarga/infQ): tipo de medida, unidade e quantidade. */
final class DacteQuantityData
{
    public function __construct(
        public readonly ?string $measure,   // tpMed (ex.: PESO BRUTO, PESO CUBADO, VOLUMES)
        public readonly string $unit,       // KG, M3, TON, UNIDADE, LITROS, MMBTU
        public readonly float $quantity,
    ) {
    }
}
