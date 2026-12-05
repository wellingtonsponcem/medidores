<?php
/**
 * Chamada direta à API do Gemini, com cascata de modelos.
 *
 * Antes existia dentro do api.php e agora mora aqui de propósito: o painel web
 * e o bot usam o MESMO proxy de OCR. Se a lista de modelos mudar, muda nos dois
 * lugares ao mesmo tempo — que é exatamente o problema que o reuso evita.
 *
 * A cascata existe porque o Gemini renomeia modelos com frequência. Em vez de
 * quebrar quando um nome sai do ar, tentamos a lista inteira e só desistimos
 * quando o erro não é 404 (quota, chave inválida, etc).
 */
require_once __DIR__ . '/Http.php';

class Gemini
{
    public const MODELOS_PADRAO = [
        // Conferido em 03/12/2026 na lista de modelos da chave: o Google aposentou
        // a linha 1.5/2.0 e o 2.5-pro e indica o 3.8-flash. O "-latest" segue o
        // nome novo sozinho quando o Google trocar de novo.
        'gemini-3.8-flash',
        'gemini-3.7-flash',
        'gemini-3.5-flash',
        'gemini-flash-latest',
        'gemini-3.6-flash',
        'gemini-2.5-flash',
        // lite por último: lê pior a foto, mas costuma estar livre quando os outros dão 503
        'gemini-flash-lite-latest',
    ];

    /**
     * @param string|null $chave chave da API (do .env ou do app_secrets)
     * @param string $corpo payload completo {contents, generationConfig}
     * @return array{ok:bool, data:?array, erro:?string, modelo:?string}
     */
    public static function gerarJson(?string $chave, string $corpo, ?array $modelos = null): array
    {
        if ($chave === null || $chave === '') {
            return ['ok' => false, 'data' => null, 'erro' => 'Nenhuma chave ativa do Gemini encontrada', 'modelo' => null];
        }

        $modelos = $modelos ?: self::MODELOS_PADRAO;
        $ultimoErro = null;

        foreach ($modelos as $modelo) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . $modelo . ':generateContent?key=' . rawurlencode($chave);
            $res = Http::postJson($url, $corpo, [], 90);

            if ($res['status'] === 200) {
                $json = json_decode($res['corpo'], true);
                return ['ok' => true, 'data' => $json, 'erro' => null, 'modelo' => $modelo];
            }

            $json = json_decode($res['corpo'], true);
            $ultimoErro = is_array($json) ? ($json['error']['message'] ?? $res['corpo']) : $res['corpo'];
            if ($res['status'] === 0) {
                $ultimoErro = 'o Gemini não respondeu a tempo (' . $modelo . ')';
            }

            // Continua a cascata se o modelo não existe (404), está sobrecarregado (429/503) ou instável (500)
            // e também quando o Google avisa que o modelo saiu do ar para esta conta
            $aposentado = in_array($res['status'], [400, 403], true)
                && preg_match('/no longer available|not found|not supported|deprecated/i', (string) $ultimoErro);
            if (!$aposentado && !in_array($res['status'], [0, 404, 429, 500, 502, 503, 504], true)) {
                break;
            }
        }

        return ['ok' => false, 'data' => null, 'erro' => (string) $ultimoErro, 'modelo' => null];
    }

    /** Extrai o texto de candidato[0] e devolve o JSON já interpretado. */
    public static function textoDoResultado($resultado): ?string
    {
        return $resultado['candidates'][0]['content']['parts'][0]['text'] ?? null;
    }
}
