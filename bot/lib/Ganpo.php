<?php
/**
 * Recargas do carro na Casa 2, lidas do Ganpo (app uber_control).
 *
 * O carro carrega na tomada da Casa 2 (Rua Inhambu), então essa energia já está
 * na conta da casa. O painel só mostra ao dono do carro quanto das recargas ele
 * já gastou desde a última conta, sem mexer no rateio.
 *
 * O token do Ganpo vale só para a rota de leitura e fica em app_secrets
 * (GANPO_TOKEN). Ele é cadastrado pelo administrador no painel e nunca vai para
 * o navegador: quem chama o Ganpo é o servidor.
 */
class Ganpo
{
    public const URL = 'https://uber-control-psi.vercel.app/api/energia-carro';
    public const SEGREDO = 'GANPO_TOKEN';
    public const INICIO_CARRO = '2026-11-27';

    /** Quem vê o cartão do carro além do admin. */
    public const USUARIOS = ['wellington'];

    /**
     * Aviso de conta de luz fechada: o Ganpo acerta o custo do carro pelo kWh real e manda ao Finpo
     * a parte da casa como conta a pagar no vencimento. Token próprio (só abre essa rota do Ganpo),
     * guardado em app_secrets.
     */
    public const URL_CONTA_LUZ = 'https://uber-control-psi.vercel.app/api/conta-luz';
    public const SEGREDO_CONTA_LUZ = 'GANPO_CONTA_LUZ_TOKEN';

    /** Últimas recargas mandadas para a tela; o total conta todas. */
    public const MAX_CARGAS = 15;

    public static function podeVer(array $usuario): bool
    {
        if (($usuario['perfil'] ?? '') === 'admin') {
            return true;
        }
        return in_array(strtolower(trim((string) ($usuario['nome'] ?? ''))), self::USUARIOS, true);
    }

    /**
     * Período em aberto: do dia da última conta da Rua Inhambu até hoje.
     *
     * `de` é o dia da leitura (para a tela); `consulta_de` é o dia seguinte. A
     * recarga do próprio dia da leitura fica na conta que fechou: o carro
     * carrega de madrugada e o leiturista passa depois, então essa energia já
     * está no relógio que ele leu (ex.: 03/12/2026, recarga às 06:48).
     *
     * @param PDO|object $pdo
     * @return array{de:string, ate:string, consulta_de:string}
     */
    public static function periodo($pdo, string $hoje): array
    {
        $stmt = $pdo->prepare('SELECT * FROM consumo_energia WHERE local_medidor = :l ORDER BY data_leitura DESC LIMIT 1');
        $stmt->execute([':l' => 'rua_inhambu']);
        $ultima = $stmt->fetch();
        $de = $ultima ? substr((string) $ultima['data_leitura'], 0, 10) : null;
        if ($de === null || !self::dataValida($de) || $de > $hoje) {
            // sem conta lançada: o mês corrente, inteiro
            $de = substr($hoje, 0, 8) . '01';
            return ['de' => $de, 'ate' => $hoje, 'consulta_de' => $de];
        }
        return ['de' => $de, 'ate' => $hoje, 'consulta_de' => self::diaSeguinte($de)];
    }

    /**
     * Resumo para o painel. Nunca lança: erro de rede ou token vira mensagem.
     *
     * @param PDO|object $pdo
     */
    public static function resumo($pdo, string $hoje): array
    {
        $token = self::token($pdo);
        $p = self::periodo($pdo, $hoje);
        if ($token === null) {
            return ['configurado' => false] + $p;
        }
        // leitura feita hoje: o período novo ainda não tem nenhum dia
        $res = $p['consulta_de'] > $p['ate']
            ? ['ok' => true] + self::normalizar([])
            : self::consultarPeriodo($token, $p['consulta_de'], $p['ate']);
        if (!$res['ok']) {
            return ['configurado' => true] + $p + $res;
        }
        $fechada = self::ultimaFechada($pdo, $token);
        return ['configurado' => true] + $p + $res + ($fechada !== null ? ['fechada' => $fechada] : []);
    }

    /** Consulta as recargas no Ganpo entre duas datas (AAAA-MM-DD). */
    public static function consultarPeriodo(string $token, string $de, string $ate): array
    {
        $url = self::URL . '?' . http_build_query(['de' => $de, 'ate' => $ate]);
        try {
            $r = Http::get($url, ['Authorization: Bearer ' . $token, 'Accept: application/json'], 10);
        } catch (Throwable $e) {
            return ['ok' => false, 'erro' => 'O Ganpo não respondeu agora.'];
        }
        if ($r['status'] === 401 || $r['status'] === 403) {
            return ['ok' => false, 'erro' => 'O Ganpo recusou o token. Cadastre um novo no painel admin.'];
        }
        $json = json_decode($r['corpo'], true);
        if ($r['status'] !== 200 || !is_array($json)) {
            return ['ok' => false, 'erro' => 'O Ganpo não respondeu agora.'];
        }
        return ['ok' => true] + self::normalizar($json);
    }

    /**
     * Comparativo Casa 2 (geral) x carro da última fatura fechada da Rua Inhambu,
     * quando ela já cobre o período em que o carregador passou a funcionar.
     *
     * @param PDO|object $pdo
     */
    public static function ultimaFechada($pdo, string $token): ?array
    {
        try {
            $stmt = $pdo->prepare('SELECT * FROM vw_energia_rateio WHERE local_medidor = :l ORDER BY data_leitura DESC LIMIT 2');
            $stmt->execute([':l' => 'rua_inhambu']);
            $linhas = $stmt->fetchAll();
        } catch (Throwable $e) {
            return null;
        }
        $atual = $linhas[0] ?? null;
        $dAtual = $atual ? substr((string) ($atual['data_leitura'] ?? ''), 0, 10) : '';
        if (!$atual || !self::dataValida($dAtual) || $dAtual < self::INICIO_CARRO) {
            return null;
        }
        $prev = $linhas[1] ?? null;
        $dPrev = $prev ? substr((string) ($prev['data_leitura'] ?? ''), 0, 10) : '';
        $temAnterior = self::dataValida($dPrev) && $dPrev < $dAtual;
        // a conta vai do dia seguinte à leitura anterior até o dia desta leitura
        $consultaDe = $temAnterior ? self::diaSeguinte($dPrev) : substr($dAtual, 0, 8) . '01';
        $res = self::consultarPeriodo($token, $consultaDe, $dAtual);
        if (!$res['ok']) {
            return null;
        }
        // o carro custou o preço do kWh DESTA conta (a iluminação pública fica
        // no resto da casa); o Ganpo estima com a tarifa dele
        $tarifa = round((float) ($atual['valor_kwh'] ?? 0), 6);
        $casa2Valor = round((float) ($atual['valor_casa_2'] ?? 0), 2);
        $carroValor = $tarifa > 0 ? round($res['kwh'] * $tarifa, 2) : $res['valor'];
        if ($casa2Valor > 0) {
            $carroValor = min($carroValor, $casa2Valor);
        }
        return [
            'de' => $temAnterior ? $dPrev : $consultaDe,
            'ate' => $dAtual,
            'casa2_kwh' => round((float) ($atual['consumo_casa_2'] ?? 0), 2),
            'casa2_valor' => $casa2Valor,
            'tarifa' => $tarifa > 0 ? $tarifa : null,
            'carro_kwh' => $res['kwh'],
            'carro_valor' => $carroValor,
            'carro_valor_ganpo' => $res['valor'],
            'quantidade' => $res['quantidade'],
            'cargas' => $res['cargas'],
        ];
    }

    /**
     * Só os campos que a tela usa, com número de verdade. O que vem de fora não
     * vai cru para o navegador.
     */
    public static function normalizar(array $json): array
    {
        $cargas = [];
        foreach ((array) ($json['cargas'] ?? []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $data = substr((string) ($c['data'] ?? ''), 0, 10);
            $cargas[] = [
                'data' => self::dataValida($data) ? $data : null,
                'kwh' => round((float) ($c['kwh'] ?? 0), 2),
                'valor' => round((float) ($c['valor'] ?? 0), 2),
                'tarifa' => round((float) ($c['tarifa'] ?? 0), 4),
                'descricao' => self::cortar(trim((string) ($c['descricao'] ?? '')), 80),
            ];
        }
        usort($cargas, fn($a, $b) => strcmp((string) $b['data'], (string) $a['data']));

        $kwh = isset($json['kwh']) ? (float) $json['kwh'] : array_sum(array_column($cargas, 'kwh'));
        $valor = isset($json['valor']) ? (float) $json['valor'] : array_sum(array_column($cargas, 'valor'));
        return [
            'kwh' => round($kwh, 2),
            'valor' => round($valor, 2),
            'quantidade' => count($cargas),
            'tarifa_media' => $kwh > 0 ? round($valor / $kwh, 4) : null,
            'cargas' => array_slice($cargas, 0, self::MAX_CARGAS),
        ];
    }

    /**
     * Resumo da última conta da Rua Inhambu no formato da rota /api/conta-luz do Ganpo.
     *
     * @param PDO|object $pdo
     * @param string|null $vencimento AAAA-MM-DD; sem ele, o gravado na própria conta
     * @param float $outrosKwh kWh da Casa 2 que outra pessoa paga (ex.: dez/2026, 8 kWh da Mirian)
     * @return array{ok:bool, corpo?:array, erro?:string}
     */
    public static function dadosContaLuz($pdo, ?string $vencimento = null, float $outrosKwh = 0): array
    {
        $stmt = $pdo->prepare('SELECT * FROM vw_energia_rateio WHERE local_medidor = :l ORDER BY data_leitura DESC LIMIT 2');
        $stmt->execute([':l' => 'rua_inhambu']);
        $linhas = $stmt->fetchAll();
        $atual = $linhas[0] ?? null;
        $prev = $linhas[1] ?? null;
        $ate = $atual ? substr((string) $atual['data_leitura'], 0, 10) : '';
        $de = $prev ? substr((string) $prev['data_leitura'], 0, 10) : '';
        if (!self::dataValida($ate) || !self::dataValida($de) || $de >= $ate) {
            return ['ok' => false, 'erro' => 'Não achei as duas últimas contas da Rua Inhambu.'];
        }
        if ($vencimento === null) {
            $b = $pdo->prepare('SELECT * FROM consumo_energia WHERE local_medidor = :l ORDER BY data_leitura DESC LIMIT 1');
            $b->execute([':l' => 'rua_inhambu']);
            $bruta = $b->fetch();
            if ($bruta && substr((string) $bruta['data_leitura'], 0, 10) === $ate && !empty($bruta['vencimento'])) {
                $vencimento = substr((string) $bruta['vencimento'], 0, 10);
            }
        }
        if ($vencimento === null || !self::dataValida($vencimento)) {
            return ['ok' => false, 'erro' => 'A conta está sem a data de vencimento. Envie `/contaluz dd/mm` com o vencimento da fatura.'];
        }
        $tarifa = (float) ($atual['valor_kwh'] ?? 0);
        $casa2 = round((float) ($atual['valor_casa_2'] ?? 0), 2);
        if ($tarifa <= 0 || $casa2 <= 0) {
            return ['ok' => false, 'erro' => 'A última conta não tem preço do kWh ou parte da Casa 2.'];
        }
        return ['ok' => true, 'corpo' => [
            'referencia' => substr($ate, 0, 7),
            'de' => $de,
            'ate' => $ate,
            'vencimento' => $vencimento,
            'tarifa_kwh' => round($tarifa, 6),
            'casa2_valor' => $casa2,
            'outros_valor' => round(max(0.0, $outrosKwh) * $tarifa, 2),
        ]];
    }

    /**
     * Manda a última conta da Rua Inhambu ao Ganpo. Nunca lança.
     *
     * @param PDO|object $pdo
     * @return array{ok:bool, erro?:string, carro?:array, casa?:array, outros?:float, finpo?:array, corpo?:array}
     */
    public static function enviarContaLuz($pdo, ?string $vencimento = null, float $outrosKwh = 0): array
    {
        $token = self::segredo($pdo, self::SEGREDO_CONTA_LUZ);
        if ($token === null) {
            return ['ok' => false, 'erro' => 'O código de acesso ao Ganpo (conta de luz) não está cadastrado.'];
        }
        $d = self::dadosContaLuz($pdo, $vencimento, $outrosKwh);
        if (!$d['ok']) {
            return $d;
        }
        try {
            $r = Http::postJson(self::URL_CONTA_LUZ, $d['corpo'], ['Authorization: Bearer ' . $token, 'Accept: application/json'], 45);
        } catch (Throwable $e) {
            return ['ok' => false, 'erro' => 'O Ganpo não respondeu agora.', 'corpo' => $d['corpo']];
        }
        $json = json_decode($r['corpo'], true);
        if ($r['status'] === 401 || $r['status'] === 403) {
            return ['ok' => false, 'erro' => 'O Ganpo recusou o código de acesso da conta de luz.', 'corpo' => $d['corpo']];
        }
        if ($r['status'] !== 200 || !is_array($json) || empty($json['ok'])) {
            $msg = is_array($json) && !empty($json['error']) ? (string) $json['error'] : 'O Ganpo não aceitou a conta.';
            return ['ok' => false, 'erro' => self::cortar($msg, 200), 'corpo' => $d['corpo']];
        }
        return [
            'ok' => true,
            'corpo' => $d['corpo'],
            'carro' => [
                'kwh' => round((float) ($json['carro']['kwh'] ?? 0), 2),
                'valor' => round((float) ($json['carro']['valor'] ?? 0), 2),
                'recargas' => (int) ($json['carro']['recargas'] ?? 0),
            ],
            'casa' => ['valor' => round((float) ($json['casa']['valor'] ?? 0), 2)],
            'outros' => round((float) ($json['outros'] ?? 0), 2),
            'finpo' => ['ok' => !empty($json['finpo']['ok']), 'erro' => isset($json['finpo']['erro']) ? self::cortar((string) $json['finpo']['erro'], 200) : null],
        ];
    }

    /** @param PDO|object $pdo */
    public static function token($pdo): ?string
    {
        return self::segredo($pdo, self::SEGREDO);
    }

    /** @param PDO|object $pdo */
    private static function segredo($pdo, string $nome): ?string
    {
        try {
            $stmt = $pdo->prepare('SELECT value FROM app_secrets WHERE name = :n LIMIT 1');
            $stmt->execute([':n' => $nome]);
            $row = $stmt->fetch();
        } catch (Throwable $e) {
            return null;
        }
        $v = $row ? trim((string) $row['value']) : '';
        return $v === '' ? null : $v;
    }

    /** Corta sem partir acento: a hospedagem tem mbstring, a máquina de teste nem sempre. */
    private static function cortar(string $t, int $max): string
    {
        return function_exists('mb_substr') ? mb_substr($t, 0, $max) : (string) preg_replace('/^(.{0,' . $max . '}).*$/su', '$1', $t);
    }

    private static function diaSeguinte(string $d): string
    {
        return date('Y-m-d', strtotime($d . ' +1 day'));
    }

    private static function dataValida(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    }
}
