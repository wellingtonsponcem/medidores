<?php
/**
 * Cartão em PNG que o bot manda junto das mensagens de rateio por casa.
 *
 * O desenho em si precisa da GD e de uma fonte TTF; a montagem dos dados e o
 * envio são testados sem elas. Rodando com `php -d extension=gd`, o arquivo
 * também confere o PNG de verdade.
 */

require __DIR__ . '/_apoio/ambiente.php';

$pdo = ambiente();
$nomes = ['casa1' => 'Rose', 'casa2' => 'Wellington', 'casa3' => 'Graça', 'loja2' => 'Fernando'];

$en = function ($d, $f, $tot, $c2, $c1, $fixo) {
    $k = ($f - $fixo) / $tot;
    return ['data_leitura' => $d, 'local_medidor' => 'rua_inhambu', 'consumo_total_edp' => $tot, 'valor_fatura_total' => $f,
        'valor_kwh' => $k, 'consumo_casa_2' => $c2, 'consumo_casa_1' => $c1, 'valor_casa_2' => $c2 * $k + $fixo / 2,
        'valor_casa_1' => $c1 * $k + $fixo / 2, 'valor_dividido_igual' => $fixo];
};
$hist = [$en('2026-11-04', 332.93, 282, 183, 99, 34.98), $en('2026-10-03', 290.1, 240, 150, 90, 0), $en('2026-09-03', 305.84, 247, 164, 83, 0)];
$agua = ['data_leitura' => '2026-11-27', 'valor_fatura_total' => 407.06, 'consumo_cesan' => 25, 'consumo_h1' => 7, 'consumo_h2' => 4,
    'consumo_h3' => 7, 'consumo_servico' => 7, 'valor_por_m3' => 16.2824, 'valor_h1' => 113.98, 'valor_h2' => 65.13,
    'valor_h3' => 113.98, 'valor_servico' => 113.98];

// ---- a ordem das casas bate com a das mensagens ----
foreach ([['agua', $agua, resp_mensagens_separadas_agua($agua, $nomes)],
          ['energia', $hist[0], resp_mensagens_separadas_energia($hist[0], $nomes)]] as [$serv, $row, $msgs]) {
    $unidades = Grafico::unidadesDasMensagens($serv, $row['local_medidor'] ?? 'rua_inhambu');
    igual(count($unidades), count($msgs), "{$serv}: uma casa para cada mensagem");
    foreach ($unidades as $i => $u) {
        ok(strpos($msgs[$i], 'Olá, *' . $nomes[$u] . '*') === 0, "{$serv}: mensagem " . ($i + 1) . " é de {$nomes[$u]}, e o cartão também");
    }
}
$av = ['local_medidor' => 'av_brasil', 'data_leitura' => '2026-11-04', 'valor_fatura_total' => 1531.91, 'consumo_total_edp' => 1372,
    'valor_kwh' => 1.1166, 'consumo_casa_1' => 584, 'valor_casa_1' => 652.07, 'consumo_casa_2' => 787.99, 'valor_casa_2' => 879.84];
$msgsAv = resp_mensagens_separadas_energia($av, $nomes);
ok(strpos($msgsAv[0], 'Graça') !== false && strpos($msgsAv[1], 'Fernando') !== false, 'Av. Brasil: Graça e depois Fernando');
igual(Grafico::unidadesDasMensagens('energia', 'av_brasil'), ['casa3', 'loja2'], 'Av. Brasil: casa3 e depois loja2');

// ---- dados do cartão ----
$d = Grafico::dadosRateio('energia', $hist[0], $hist, 'casa2', $nomes);
aproximado($d['minha'], $hist[0]['valor_casa_2'], 'parte da Casa 2');
igual($d['saudacao'], 'Olá, Wellington!', 'saúda pelo nome do cadastro');
aproximado(array_sum(array_column($d['fatias'], 'valor')), 332.93, 'as fatias somam a fatura', 0.01);
igual(count(array_filter($d['fatias'], fn($f) => $f['minha'])), 1, 'só uma fatia é a da casa');
ok((bool) array_filter($d['linhas'], fn($l) => $l[0] === 'Iluminação pública (metade)' && $l[1] === fmt_moeda(17.49)), 'mostra a metade da iluminação');
igual($d['linhas'][0][1], '183 kWh', 'consumo inteiro sem ",00"');
igual(array_column($d['barras'], 'rotulo'), ['Set', 'Out', 'Nov'], 'barras do mais antigo para o atual');
igual(array_column($d['barras'], 'valor'), [164.0, 150.0, 183.0], 'barras com o consumo da casa');

$dc1 = Grafico::dadosRateio('energia', $hist[1], [$hist[1]], 'casa1', $nomes);
igual($dc1['barras'], [], 'com um mês só, sem barras');
ok(!array_filter($dc1['linhas'], fn($l) => strpos($l[0], 'Iluminação') !== false), 'conta sem parte fixa não mostra iluminação');

$da = Grafico::dadosRateio('agua', $agua, [$agua], 'casa3', $nomes);
aproximado($da['minha'], 113.98, 'água: parte da Casa 3 (H3)');
ok(in_array('Área comum', array_column($da['fatias'], 'nome'), true), 'água: área comum aparece na rosca');
igual($da['unidade'], 'm³', 'água em m³');

$dav = Grafico::dadosRateio('energia', $av, [$av], 'loja2', $nomes);
aproximado($dav['minha'], 652.07, 'Av. Brasil: Loja 2 usa a coluna casa_1');
igual(Grafico::dadosRateio('agua', $agua, [$agua], 'loja2', $nomes), null, 'Loja 2 não tem água');

// ---- envio ----
putenv('TELEGRAM_BOT_TOKEN=teste');
$chamadas = [];
Http::$transporte = function ($url, $op) use (&$chamadas) {
    $metodo = substr($url, strrpos($url, '/') + 1);
    $chamadas[] = ['metodo' => $metodo, 'arquivo' => $op['arquivo'] ?? null, 'corpo' => $op['corpo'] ?? ''];
    if ($metodo === 'sendPhoto') {
        return ['status' => 200, 'corpo' => json_encode(['ok' => true, 'result' => ['photo' => [['file_id' => 'peq'], ['file_id' => 'FOTO1']]]])];
    }
    return ['status' => 200, 'corpo' => json_encode(['ok' => true, 'result' => []])];
};
$pdo->tabelas['vw_energia_rateio'] = $hist;
$msgs = resp_mensagens_separadas_energia($hist[0], $nomes);

// sem GD nem desenho: só texto, como antes
Grafico::$desenhoFalso = null;
Grafico::$fonteForcada = __DIR__ . '/nao-existe.ttf';
Grafico::enviarSeparadas([10, 20], 'energia', $hist[0], $msgs, $nomes);
igual(array_column($chamadas, 'metodo'), ['sendMessage', 'sendMessage', 'sendMessage', 'sendMessage'], 'sem gráfico, manda só o texto');
Grafico::$fonteForcada = null;

// com desenho: foto com a mensagem na legenda, enviada uma vez e reaproveitada
$chamadas = [];
$desenhados = [];
Grafico::$desenhoFalso = function (array $dados) use (&$desenhados) { $desenhados[] = $dados; return "\x89PNG-falso"; };
Grafico::enviarSeparadas([10, 20], 'energia', $hist[0], $msgs, $nomes);
igual(array_column($chamadas, 'metodo'), ['sendPhoto', 'sendPhoto', 'sendPhoto', 'sendPhoto'], 'cada casa vira foto para cada admin');
ok($chamadas[0]['arquivo'] !== null && $chamadas[0]['arquivo']['nome'] === 'rateio.png', 'primeiro envio sobe o PNG');
ok(strpos($chamadas[0]['corpo'], "\x89PNG-falso") !== false, 'o corpo leva os bytes da imagem');
ok(strpos($chamadas[0]['corpo'], 'Wellington') !== false, 'a legenda é a mensagem da casa');
igual($chamadas[1]['arquivo'], null, 'segundo admin recebe pelo file_id, sem subir de novo');
ok(strpos($chamadas[1]['corpo'], 'FOTO1') !== false, 'usa o file_id devolvido');
igual(count($desenhados), 2, 'desenha uma vez por casa, não por admin');
igual(count($desenhados[0]['barras']), 3, 'as barras vêm do histórico do banco');

// foto recusada: cai para o texto
$chamadas = [];
Http::$transporte = function ($url, $op) use (&$chamadas) {
    $metodo = substr($url, strrpos($url, '/') + 1);
    $chamadas[] = ['metodo' => $metodo];
    return ['status' => 400, 'corpo' => json_encode(['ok' => $metodo !== 'sendPhoto', 'description' => 'x'])];
};
Grafico::enviarSeparadas([10], 'energia', $hist[0], [$msgs[0]], $nomes);
igual(array_column($chamadas, 'metodo'), ['sendPhoto', 'sendPhoto', 'sendMessage'], 'foto falhou (com e sem Markdown): manda o texto');

// mensagem longa demais para legenda: foto sem legenda + texto
$chamadas = [];
Http::$transporte = function ($url, $op) use (&$chamadas) {
    $metodo = substr($url, strrpos($url, '/') + 1);
    $chamadas[] = ['metodo' => $metodo, 'corpo' => $op['corpo'] ?? ''];
    return ['status' => 200, 'corpo' => json_encode(['ok' => true, 'result' => ['photo' => [['file_id' => 'F']]]])];
};
Grafico::enviarSeparadas([10], 'energia', $hist[0], [str_repeat('a', 1200)], $nomes);
igual(array_column($chamadas, 'metodo'), ['sendPhoto', 'sendMessage'], 'texto longo: foto e depois a mensagem');
ok(strpos($chamadas[0]['corpo'], 'caption') === false, 'a foto vai sem legenda');
Grafico::$desenhoFalso = null;

// ---- PNG de verdade (só quando a GD está carregada) ----
if (function_exists('imagecreatetruecolor') && Grafico::disponivel()) {
    $png = Grafico::cartao($d);
    ok(is_string($png) && substr($png, 0, 8) === "\x89PNG\r\n\x1a\n", 'GD: gera um PNG válido');
    $tam = getimagesizefromstring($png);
    igual($tam[0] ?? null, 900, 'GD: 900 px de largura');
    ok(($tam[1] ?? 0) > 1000, 'GD: altura cabe rosca, detalhes e barras');
} else {
    igual(Grafico::cartao($d), null, 'sem GD/fonte: não desenha e não quebra');
}

encerrarTeste();
