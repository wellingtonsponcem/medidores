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
     * @param PDO|object $pdo
     * @return array{de:string, ate:string}
     */
    public static function periodo($pdo, string $hoje): array
    {
        $stmt = $pdo->prepare('SELECT * FROM consumo_energia WHERE local_medidor = :l ORDER BY data_leitura DESC LIMIT 1');
        $stmt->execute([':l' => 'rua_inhambu']);
        $ultima = $stmt->fetch();
        $de = $ultima ? substr((string) $ultima['data_leitura'], 0, 10) : null;
        if ($de === null || !self::dataValida($de) || $de > $hoje) {
            // sem conta lançada: o mês corrente
            $de = substr($hoje, 0, 8) . '01';
        }
        return ['de' => $de, 'ate' => $hoje];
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
        $res = self::consultarPeriodo($token, $p['de'], $p['ate']);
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
        if (!self::dataValida($dPrev) || $dPrev > $dAtual) {
            $dPrev = substr($dAtual, 0, 8) . '01';
        }
        $res = self::consultarPeriodo($token, $dPrev, $dAtual);
        if (!$res['ok']) {
            return null;
        }
        return [
            'de' => $dPrev,
            'ate' => $dAtual,
            'casa2_kwh' => round((float) ($atual['consumo_casa_2'] ?? 0), 2),
            'casa2_valor' => round((float) ($atual['valor_casa_2'] ?? 0), 2),
            'carro_kwh' => $res['kwh'],
            'carro_valor' => $res['valor'],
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

    /** @param PDO|object $pdo */
    public static function token($pdo): ?string
    {
        try {
            $stmt = $pdo->prepare('SELECT value FROM app_secrets WHERE name = :n LIMIT 1');
            $stmt->execute([':n' => self::SEGREDO]);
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

    private static function dataValida(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
    }
}
