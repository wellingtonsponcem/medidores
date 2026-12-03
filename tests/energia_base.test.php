<?php
/**
 * Base do rateio de energia — a conta de 12/2026 da Rua Inhambu.
 *
 * A última linha gravada (04/11) tinha leitura_interno 5202 e
 * leitura_interno_anterior_ref 5019 (a base de outubro). O bot usava o 5019
 * como base da leitura nova e mostrou 407 kWh para a Casa 2 (5426 - 5019),
 * mais que a fatura inteira (283 kWh). O certo é 5426 - 5202 = 224 kWh.
 */

require __DIR__ . '/_apoio/ambiente.php';

$pdo = ambiente();
$pdo->semeando('consumo_energia', [
    'id' => 'seed-nov', 'data_leitura' => '2026-11-04', 'local_medidor' => 'rua_inhambu',
    'leitura_padrao' => 278, 'leitura_interno' => 5202, 'leitura_interno_2' => null,
    'leitura_interno_anterior_ref' => 5019, 'leitura_interno_2_anterior_ref' => null,
    'valor_fatura_total' => 330.00, 'valor_dividido_igual' => 34.98,
]);

// ---- a base é a leitura da última linha, não a referência dela ----
$base = energia_base_anterior(Banco::ultimaEnergiaBruta('rua_inhambu'));
igual($base['interno_ref'], 5202.0, 'base da Casa 2 é a última leitura gravada');
igual(energia_base_anterior(null)['interno_ref'], null, 'sem leitura anterior, sem base');

$dez = ['data' => '2026-12-03', 'local' => 'rua_inhambu', 'padrao' => 283, 'interno' => 5426,
    'interno2' => null, 'fatura' => 336.24, 'fixo' => 34.98, 'origem' => 'foto'];

// ---- prévia sem ref1 no payload ----
$r = Pendencia::rateioDaPendencia(['tipo' => 'energia', 'payload' => $dez]);
igual($r['consumo_interno'], 224.0, 'Casa 2 consumiu 224 kWh (5426 - 5202)');
igual($r['consumo_externo'], 59.0, 'Casa 1 fica com os 59 kWh restantes');
igual(round($r['valor_interno'], 2), 255.94, 'Casa 2 paga R$ 255,94');
igual(round($r['valor_externo'], 2), 80.30, 'Casa 1 paga R$ 80,30');
igual(round($r['diferenca'], 2), 0.0, 'sem diferença negativa');

// ---- a prévia usa a mesma referência que vai ser gravada ----
$r2 = Pendencia::rateioDaPendencia(['tipo' => 'energia', 'payload' => ['ref1' => 5202] + $dez]);
igual($r2['consumo_interno'], 224.0, 'com ref1 gravada, mesmo consumo');

// ---- digitado pelo texto: ref1 gravada é a última leitura ----
$t = Interpretacao::analisar('energia padrao 283 interno 5426 fatura 336,24 iluminação 34,98', 'admin');
igual($t['payload']['ref1'], 5202.0, 'lançamento por texto grava a base certa');

encerrarTeste();
