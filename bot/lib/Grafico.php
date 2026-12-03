<?php
/**
 * Cartão em PNG do rateio de uma casa, para o bot mandar junto da mensagem.
 *
 * O Telegram não mostra SVG como foto, e a hospedagem compartilhada pode não
 * ter Imagick com SVG. Então o desenho é feito direto em PNG com a GD, no
 * mesmo visual do painel do celular (morador-mobile.css): rosca com a parte
 * da casa destacada e barras do consumo dos últimos meses.
 *
 * Sem GD ou sem uma fonte TTF, disponivel() devolve false e o bot manda só o
 * texto, como antes. O gráfico nunca impede a mensagem de sair.
 */
class Grafico
{
    /** Desenha em 2x e reduz: a GD não suaviza arco preenchido. */
    private const ESCALA = 2;
    private const LARGURA = 900;

    private const UNIDADE = ['casa1' => 'Casa 1', 'casa2' => 'Casa 2', 'casa3' => 'Casa 3', 'loja2' => 'Loja 2'];
    private const LOCAL = ['rua_inhambu' => 'Rua Inhambu', 'av_brasil' => 'Av. Brasil'];
    private const MESES = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];

    private const CORES = [
        'energia' => ['#0a6fc7', '#9cc9f2'],
        'agua' => ['#0284a8', '#8fd6ea'],
    ];
    private const CINZAS = ['#c9d3de', '#dde3ea', '#b7c3d0'];

    /** Fonte usada nos testes ou definida no ambiente; null = procurar. */
    public static ?string $fonteForcada = null;

    /** @var callable|null testes trocam o desenho: fn(array $dados): ?string */
    public static $desenhoFalso = null;

    // ================================================================ dados

    /**
     * Em que ordem as casas aparecem nas mensagens separadas
     * (resp_mensagens_separadas_agua / _energia). O índice casa com o da mensagem.
     *
     * @return string[]
     */
    public static function unidadesDasMensagens(string $servico, string $local = 'rua_inhambu'): array
    {
        if ($servico === 'agua') {
            return ['casa1', 'casa2', 'casa3'];
        }
        return $local === 'av_brasil' ? ['casa3', 'loja2'] : ['casa2', 'casa1'];
    }

    /** Colunas de valor e consumo de uma casa na linha da view. */
    private static function colunas(string $servico, string $local, string $unidade): ?array
    {
        if ($servico === 'agua') {
            $h = ['casa1' => 'h1', 'casa2' => 'h2', 'casa3' => 'h3'][$unidade] ?? null;
            return $h ? ['valor_' . $h, 'consumo_' . $h] : null;
        }
        $mapa = $local === 'av_brasil'
            ? ['loja2' => 'casa_1', 'casa3' => 'casa_2']
            : ['casa1' => 'casa_1', 'casa2' => 'casa_2'];
        $c = $mapa[$unidade] ?? null;
        return $c ? ['valor_' . $c, 'consumo_' . $c] : null;
    }

    /**
     * Monta o que o cartão mostra. Função pura: testável sem GD.
     *
     * @param array $row       linha do rateio (view)
     * @param array $historico linhas da mesma view, mais recente primeiro (inclui $row)
     * @param array $nomes     perfil => nome do morador
     */
    public static function dadosRateio(string $servico, array $row, array $historico, string $unidade, array $nomes): ?array
    {
        $local = $servico === 'agua' ? '' : (string) ($row['local_medidor'] ?? 'rua_inhambu');
        $col = self::colunas($servico, $local, $unidade);
        if ($col === null) {
            return null;
        }
        $un = $servico === 'agua' ? 'm³' : 'kWh';
        $rotulo = function (string $u) use ($nomes): string {
            $casa = self::UNIDADE[$u] ?? $u;
            $nome = trim((string) ($nomes[$u] ?? ''));
            return ($nome !== '' && $nome !== $casa) ? "{$nome} · {$casa}" : $casa;
        };

        $unidades = $servico === 'agua' ? ['casa1', 'casa2', 'casa3']
            : ($local === 'av_brasil' ? ['loja2', 'casa3'] : ['casa1', 'casa2']);
        $fatias = [];
        foreach ($unidades as $u) {
            $c = self::colunas($servico, $local, $u);
            $fatias[] = ['nome' => $rotulo($u), 'valor' => (float) ($row[$c[0]] ?? 0), 'minha' => $u === $unidade];
        }
        $total = (float) ($row['valor_fatura_total'] ?? 0);
        if ($servico === 'agua') {
            $fatias[] = ['nome' => 'Área comum', 'valor' => (float) ($row['valor_servico'] ?? 0), 'minha' => false];
        } else {
            $resto = $total - array_sum(array_column($fatias, 'valor'));
            if ($resto > 0.5) {
                $fatias[] = ['nome' => 'Diferença da fatura', 'valor' => $resto, 'minha' => false];
            }
        }

        $minha = (float) ($row[$col[0]] ?? 0);
        $consumo = (float) ($row[$col[1]] ?? 0);
        $preco = (float) ($servico === 'agua' ? ($row['valor_por_m3'] ?? 0) : ($row['valor_kwh'] ?? 0));
        $fixo = $servico === 'energia' ? (float) ($row['valor_dividido_igual'] ?? 0) : 0.0;

        $linhas = [['Consumo da casa', fmt_num($consumo, abs($consumo - round($consumo)) < 0.005 ? 0 : 2) . ' ' . $un]];
        $linhas[] = ['Preço do ' . $un . ($fixo > 0 ? ' (sem iluminação)' : ''), fmt_moeda($preco)];
        if ($fixo > 0) {
            $linhas[] = ['Iluminação pública (metade)', fmt_moeda($fixo / 2)];
        }
        $linhas[] = [$servico === 'agua' ? 'Fatura da CESAN' : 'Fatura da EDP', fmt_moeda($total)];

        $barras = [];
        foreach (array_reverse(array_slice($historico, 0, 6)) as $h) {
            if (!preg_match('/^\d{4}-(\d{2})/', (string) ($h['data_leitura'] ?? ''), $m)) {
                continue;
            }
            $barras[] = ['rotulo' => self::MESES[(int) $m[1] - 1], 'valor' => (float) ($h[$col[1]] ?? 0)];
        }

        $nomeMorador = trim((string) ($nomes[$unidade] ?? '')) ?: (self::UNIDADE[$unidade] ?? '');
        $titServ = $servico === 'agua' ? 'Água' : 'Energia · ' . (self::LOCAL[$local] ?? '');
        return [
            'servico' => $servico,
            'saudacao' => "Olá, {$nomeMorador}!",
            'subtitulo' => $titServ . ' · ' . fmt_mes_ref($row['data_leitura'] ?? null),
            'fatias' => $fatias,
            'total' => $total,
            'minha' => $minha,
            'linhas' => $linhas,
            'barras' => count($barras) >= 2 ? $barras : [],
            'unidade' => $un,
        ];
    }

    /**
     * Manda as mensagens por casa, cada uma como foto (cartão PNG) com a mensagem
     * na legenda. Sem GD/fonte, ou se a foto falhar, vai só o texto, como antes.
     * A imagem sobe uma vez; os outros destinatários recebem pelo file_id.
     */
    public static function enviarSeparadas(array $chatIds, string $servico, array $row, array $msgs, array $nomes): void
    {
        $local = (string) ($row['local_medidor'] ?? 'rua_inhambu');
        $unidades = self::unidadesDasMensagens($servico, $local);
        $comGrafico = self::disponivel() && !empty($row);
        $historico = $comGrafico ? Banco::historicoRateio($servico, $local, 6) : [];
        foreach ($msgs as $i => $msg) {
            $png = ($comGrafico && isset($unidades[$i]))
                ? self::cartao(self::dadosRateio($servico, $row, $historico ?: [$row], $unidades[$i], $nomes))
                : null;
            $fileId = null;
            foreach ($chatIds as $cid) {
                if ($png === null) {
                    Telegram::enviarMensagem($cid, $msg);
                    continue;
                }
                // legenda de foto tem limite de 1024 caracteres
                $cabe = strlen($msg) <= 1000;
                $r = Telegram::enviarFotoGerada($cid, $fileId === null ? $png : '', $cabe ? $msg : null, $fileId);
                if ($r['ok'] && $r['file_id'] !== null) {
                    $fileId = $r['file_id'];
                }
                if (!$r['ok'] || !$cabe) {
                    Telegram::enviarMensagem($cid, $msg);
                }
            }
        }
    }

    // ================================================================ desenho

    public static function disponivel(): bool
    {
        if (self::$desenhoFalso !== null) {
            return true;
        }
        return function_exists('imagecreatetruecolor') && function_exists('imagettftext')
            && function_exists('imagepng') && self::fonte(false) !== null;
    }

    /**
     * Fonte TTF: a da pasta do bot, a do sistema do servidor (DejaVu/Liberation
     * costumam existir na hospedagem) ou, para testar no Windows, a do sistema.
     */
    public static function fonte(bool $negrito): ?string
    {
        if (self::$fonteForcada !== null) {
            return is_file(self::$fonteForcada) ? self::$fonteForcada : null;
        }
        $pasta = dirname(__DIR__) . '/fontes/';
        $listas = [
            false => [$pasta . 'DejaVuSans.ttf', '/usr/share/fonts/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf', '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf',
                '/usr/share/fonts/google-droid/DroidSans.ttf',
                '/usr/share/fonts/liberation/LiberationSans-Regular.ttf', '/usr/share/fonts/liberation-sans/LiberationSans-Regular.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf', 'C:/Windows/Fonts/segoeui.ttf', 'C:/Windows/Fonts/arial.ttf'],
            true => [$pasta . 'DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/google-droid/DroidSans-Bold.ttf',
                '/usr/share/fonts/liberation/LiberationSans-Bold.ttf', '/usr/share/fonts/liberation-sans/LiberationSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf', 'C:/Windows/Fonts/segoeuib.ttf', 'C:/Windows/Fonts/arialbd.ttf'],
        ];
        foreach ($listas[$negrito] as $f) {
            if (@is_file($f)) {
                return $f;
            }
        }
        return $negrito ? self::fonte(false) : null;
    }

    /** PNG do cartão, ou null se não der para desenhar. Nunca lança. */
    public static function cartao(?array $d): ?string
    {
        if ($d === null || !self::disponivel()) {
            return null;
        }
        try {
            if (self::$desenhoFalso !== null) {
                return (self::$desenhoFalso)($d);
            }
            return self::desenhar($d);
        } catch (Throwable $e) {
            error_log('[grafico] ' . $e->getMessage());
            return null;
        }
    }

    private static function desenhar(array $d): string
    {
        $S = self::ESCALA;
        $W = self::LARGURA;
        [$acento, $suave] = self::CORES[$d['servico']] ?? self::CORES['energia'];

        $fatias = array_values(array_filter($d['fatias'], fn($f) => $f['valor'] > 0.004));
        $temBarras = !empty($d['barras']);
        // alturas em 1x
        $yRosca = 470;
        $yLegenda = $yRosca + 170 + 64;
        $yLinhas = $yLegenda + count($fatias) * 46 + 18;
        $yBarras = $yLinhas + count($d['linhas']) * 46 + 30;
        $H = ($temBarras ? $yBarras + 300 : $yBarras) + 70;

        $im = imagecreatetruecolor($W * $S, $H * $S);
        $c = fn(string $hex) => imagecolorallocate($im, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
        $fundo = $c('#eef2f6');
        $branco = $c('#ffffff');
        $tinta = $c('#13202f');
        $cinza = $c('#5b6b7d');
        $linha = $c('#e3e8ef');
        imagefill($im, 0, 0, $fundo);

        $reg = self::fonte(false);
        $neg = self::fonte(true);
        $txt = function (float $px, float $x, float $y, string $t, $cor, bool $negrito = false, string $alinha = 'e') use ($im, $S, $reg, $neg) {
            $f = $negrito ? $neg : $reg;
            $tam = $px * $S * 0.75;
            $caixa = imagettfbbox($tam, 0, $f, $t);
            $larg = $caixa[2] - $caixa[0];
            $xx = $x * $S;
            if ($alinha === 'd') {
                $xx -= $larg;
            } elseif ($alinha === 'c') {
                $xx -= $larg / 2;
            }
            imagettftext($im, $tam, 0, (int) round($xx), (int) round($y * $S), $cor, $f, $t);
        };

        // faixa azul-marinho do topo
        imagefilledrectangle($im, 0, 0, $W * $S, 300 * $S, $c('#0d2340'));
        $txt(22, 48, 64, 'D-Meter', $c($suave), true);
        $txt(42, 48, 128, self::cortar($d['saudacao'], 30), $branco, true);
        $txt(24, 48, 172, $d['subtitulo'], $c('#b8c6d8'));

        // cartão branco
        self::retanguloArredondado($im, 32 * $S, 220 * $S, ($W - 32) * $S, ($H - 32) * $S, 28 * $S, $branco);

        // rosca
        $cx = (int) ($W / 2 * $S);
        $cy = (int) ($yRosca * $S);
        $R = 170 * $S;
        $r = 118 * $S;
        $total = array_sum(array_column($fatias, 'valor'));
        $ang = -90.0;
        $ci = 0;
        foreach ($fatias as $i => $f) {
            $cor = $f['minha'] ? $c($acento) : $c(self::CINZAS[$ci++ % count(self::CINZAS)]);
            $fatias[$i]['cor'] = $cor;
            $graus = $total > 0 ? $f['valor'] / $total * 360 : 0;
            $fol = count($fatias) > 1 ? min(1.6, $graus / 4) : 0;
            if ($graus - $fol > 0.2) {
                imagefilledarc($im, $cx, $cy, 2 * $R, 2 * $R, (int) round($ang + $fol / 2), (int) round($ang + $graus - $fol / 2), $cor, IMG_ARC_PIE);
            }
            $ang += $graus;
        }
        imagefilledellipse($im, $cx, $cy, 2 * $r, 2 * $r, $branco);
        $txt(24, $W / 2, $yRosca - 34, 'Sua parte', $cinza, false, 'c');
        $txt(44, $W / 2, $yRosca + 22, fmt_moeda($d['minha']), $tinta, true, 'c');
        $txt(22, $W / 2, $yRosca + 62, 'de ' . fmt_moeda($d['total']), $cinza, false, 'c');

        // legenda
        $y = $yLegenda;
        foreach ($fatias as $f) {
            imagefilledellipse($im, 84 * $S, (int) (($y - 9) * $S), 18 * $S, 18 * $S, $f['cor']);
            $txt(25, 108, $y, self::cortar($f['nome'], 32), $f['minha'] ? $tinta : $cinza, $f['minha']);
            $txt(25, $W - 72, $y, fmt_moeda($f['valor']), $tinta, true, 'd');
            $y += 46;
        }

        // detalhes
        $y = $yLinhas;
        foreach ($d['linhas'] as [$rot, $val]) {
            imagefilledrectangle($im, 72 * $S, (int) (($y - 4) * $S), ($W - 72) * $S, (int) (($y - 4) * $S + $S), $linha);
            $txt(23, 72, $y + 32, $rot, $cinza);
            $txt(23, $W - 72, $y + 32, $val, $tinta, true, 'd');
            $y += 46;
        }

        // barras do consumo
        if ($temBarras) {
            $txt(25, 72, $yBarras + 20, 'Consumo dos últimos meses (' . $d['unidade'] . ')', $tinta, true);
            $barras = $d['barras'];
            $max = max(array_merge([0.0001], array_column($barras, 'valor')));
            $n = count($barras);
            $area = $W - 144;
            $passo = $area / $n;
            $larg = min(70, $passo * 0.62);
            $base = $yBarras + 240;
            $alt = 150;
            foreach ($barras as $i => $b) {
                $meio = 72 + $passo * ($i + 0.5);
                $h = max(4, $b['valor'] / $max * $alt);
                $atual = $i === $n - 1;
                self::retanguloArredondado($im, (int) (($meio - $larg / 2) * $S), (int) (($base - $h) * $S),
                    (int) (($meio + $larg / 2) * $S), (int) ($base * $S), 6 * $S, $c($atual ? $acento : $suave), true);
                $txt(19, $meio, $base - $h - 10, fmt_num($b['valor'], 0), $atual ? $tinta : $cinza, $atual, 'c');
                $txt(19, $meio, $base + 30, $b['rotulo'], $atual ? $tinta : $cinza, $atual, 'c');
            }
        }

        $txt(19, $W / 2, $H - 52, 'wedistinto.com/medidores', $cinza, false, 'c');

        $saida = imagecreatetruecolor($W, $H);
        imagecopyresampled($saida, $im, 0, 0, 0, 0, $W, $H, $W * $S, $H * $S);
        imagedestroy($im);
        ob_start();
        imagepng($saida, null, 6);
        imagedestroy($saida);
        return (string) ob_get_clean();
    }

    /** Retângulo de cantos redondos; $soTopo arredonda só em cima (barra). */
    private static function retanguloArredondado($im, int $x1, int $y1, int $x2, int $y2, int $raio, $cor, bool $soTopo = false): void
    {
        $raio = (int) min($raio, ($x2 - $x1) / 2, ($y2 - $y1) / 2);
        if ($raio < 1) {
            imagefilledrectangle($im, $x1, $y1, $x2, $y2, $cor);
            return;
        }
        imagefilledrectangle($im, $x1 + $raio, $y1, $x2 - $raio, $y2, $cor);
        imagefilledrectangle($im, $x1, $y1 + $raio, $x2, $soTopo ? $y2 : $y2 - $raio, $cor);
        $d = 2 * $raio;
        imagefilledellipse($im, $x1 + $raio, $y1 + $raio, $d, $d, $cor);
        imagefilledellipse($im, $x2 - $raio, $y1 + $raio, $d, $d, $cor);
        if (!$soTopo) {
            imagefilledellipse($im, $x1 + $raio, $y2 - $raio, $d, $d, $cor);
            imagefilledellipse($im, $x2 - $raio, $y2 - $raio, $d, $d, $cor);
        }
    }

    private static function cortar(string $t, int $max): string
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($t) > $max ? mb_substr($t, 0, $max - 1) . '…' : $t;
        }
        return strlen($t) > $max * 2 ? substr($t, 0, $max) . '…' : $t;
    }
}
