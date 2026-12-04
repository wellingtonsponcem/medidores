<?php
/**
 * Av. Brasil: a foto do relógio vale para o cálculo, o Tuya só confere.
 *
 * Conta de 12/2026: 1.479 kWh, R$ 1.659,56. A foto da Loja 02 deu 04073
 * (659 kWh no mês). O bot pegava a Casa 03 do Tuya (826,8 kWh), e as duas
 * unidades juntas pagavam 6,8 kWh a mais que a fatura. Pela foto, a Casa 03
 * fica com o resto: 1.479 − 659 = 820 kWh.
 */

require __DIR__ . '/_apoio/ambiente.php';

function geminiDevolve(array $valores): void
{
    Http::$transporte = fn() => ['status' => 200, 'corpo' => json_encode([
        'candidates' => [['content' => ['parts' => [['text' => json_encode($valores)]]]]],
    ])];
}

$pdo = ambiente();
$pdo->tabelas['app_secrets']['GEMINI_API_KEY'] = ['name' => 'GEMINI_API_KEY', 'value' => 'chave-de-teste'];
$pdo->semeando('consumo_energia', [
    'id' => 'seed-av-nov', 'data_leitura' => '2026-11-04', 'local_medidor' => 'av_brasil',
    'leitura_padrao' => 1400, 'leitura_interno' => 10000.0, 'leitura_interno_2' => 3414,
    'leitura_interno_anterior_ref' => 9200, 'leitura_interno_2_anterior_ref' => 2800,
    'valor_fatura_total' => 1500.00, 'valor_dividido_igual' => 0,
]);
// o Tuya do dia da fatura já está no banco: o teste não dispara a coleta real
$pdo->tabelas['leitura_energia'][] = ['id' => 't-dez', 'valor_extraido' => 10826.8,
    'data_leitura' => '2026-12-03 10:00:00', 'medidor_id' => 'x'];

// ---- regra pura ----
$c = energia_av_brasil_casa03(1479, 4073, 3414, 10000.0, 10826.8);
igual($c['fonte'], 'foto', 'com a foto da Loja 02, a Casa 03 sai pela foto');
aproximado($c['consumo_casa3'], 820.0, 'Casa 03 = 1.479 − 659 = 820 kWh');
aproximado($c['interno'] - $c['ref1'], 820.0, 'leitura − referência gravada dá os 820 kWh (o que a view calcula)');
aproximado($c['interno'], 10826.8, 'o contador gravado continua sendo o do Tuya');
aproximado((float) $c['consumo_tuya'], 826.8, 'o Tuya fica como conferência: 826,8 kWh');
ok(strpos(implode(' ', $c['avisos']), 'Conferência Tuya') !== false, 'a conferência com o Tuya aparece');
ok(strpos(implode(' ', $c['avisos']), 'diferença de 6,80 kWh') !== false, 'com a diferença de 6,8 kWh');

$semTuya = energia_av_brasil_casa03(1479, 4073, 3414, 10000.0, null);
aproximado($semTuya['interno'] - $semTuya['ref1'], 820.0, 'sem o Tuya, a foto ainda decide');

$semFoto = energia_av_brasil_casa03(1479, null, 3414, 10000.0, 10826.8);
igual($semFoto['fonte'], 'tuya', 'sem foto da Loja 02 o Tuya entra só para não travar');
ok(strpos(implode(' ', $semFoto['avisos']), 'pedir a foto') !== false, 'e o admin é avisado para pedir a foto');

// ---- fatura + foto guardada da Loja 02 ----
Banco::salvarLeituraFoto('ULTIMO_WATIMETRO_LOJA2', 4073);
geminiDevolve(['faturaTotal' => 1659.56, 'leituraPadrao' => 1479, 'local' => 'av_brasil', 'dataLeitura' => '2026-12-03']);
$fatura = [['papel' => 'fatura_energia', 'data' => 'AAAA', 'mimeType' => 'image/jpeg']];
$m = Ocr::montarEnergia('av_brasil', $fatura, null, true);
ok($m['ok'], 'fatura lida');
igual($m['payload']['interno2'], 4073.0, 'Loja 02 pela foto');

$p = ['tipo' => 'energia', 'payload' => $m['payload']];
$r = Pendencia::rateioDaPendencia($p);
aproximado($r['consumo_externo'], 659.0, 'Loja 02: 659 kWh');
aproximado($r['consumo_interno'], 820.0, 'Casa 03: 820 kWh (não os 826,8 do Tuya)');
aproximado($r['valor_interno'] + $r['valor_externo'], 1659.56, 'as duas juntas pagam exatamente a fatura', 0.005);
aproximado($r['valor_kwh'], 1659.56 / 1479, 'kWh = total da fatura ÷ kWh da fatura');
aproximado($r['diferenca'], 0.0, 'sem kWh sobrando nem faltando');

$id = Pendencia::criar(1, 'energia', $m['payload']);
$texto = Pendencia::texto(Banco::pendencia($id), []);
ok(strpos($texto, 'Conferência Tuya') !== false, 'a pendência mostra a conferência com o Tuya');
ok(strpos($texto, '(fatura − Loja 02)') !== false, 'e diz de onde saiu a Casa 03');

// ---- o que vai para o banco bate com a view ----
$idE = Banco::inserirEnergia($m['payload'] + ['ref2' => null]);
$linha = end($pdo->tabelas['consumo_energia']);
aproximado((float) $linha['leitura_interno'] - (float) $linha['leitura_interno_anterior_ref'], 820.0,
    'gravado: leitura_interno − leitura_interno_anterior_ref = 820 (Casa 03 na view)');
array_pop($pdo->tabelas['consumo_energia']);

// ---- foto da Loja 02 mandada junto com a fatura ----
Banco::salvarLeituraFoto('ULTIMO_WATIMETRO_LOJA2', 3414); // a guardada é a velha
geminiDevolve(['faturaTotal' => 1659.56, 'leituraPadrao' => 1479, 'local' => 'av_brasil',
    'dataLeitura' => '2026-12-03', 'leituraInterno' => 4073]);
$junto = Ocr::montarEnergia('av_brasil', array_merge($fatura, [['papel' => 'interno', 'data' => 'BBBB', 'mimeType' => 'image/jpeg']]), null, true);
igual($junto['payload']['interno2'], 4073.0, 'a foto do relógio na mesma mensagem é a Loja 02, não o Tuya');
aproximado($junto['payload']['interno'] - $junto['payload']['ref1'], 820.0, 'e a Casa 03 continua 820 kWh');

encerrarTeste();
