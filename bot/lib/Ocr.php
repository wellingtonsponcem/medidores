<?php
/**
 * OCR das faturas e dos medidores pelo Gemini.
 *
 * Os prompts são a tradução literal dos que o painel admin usa em
 * processarImagens(). As regras ali foram ajustadas ao longo do tempo por
 * causa de erros reais — dígito vermelho virando leitura, zeros à esquerda,
 * leitura anterior trocada com a atual — e reescrever do zero aqui seria
 * jogar fora essa correção. Por isso o texto muda junto com o painel.
 */
class Ocr
{
    /** Ordem em que as imagens são apresentadas ao modelo. */
    public const PAPEIS_AGUA = ['fatura', 'h1', 'h2', 'h3'];
    public const PAPEIS_ENERGIA = ['fatura', 'interno'];

    /** Relógio que cada imóvel recebe por foto, e a coluna do rateio onde ele vai parar. */
    public const RELOGIO_POR_FOTO = [
        'av_brasil' => ['chave' => 'ULTIMO_WATIMETRO_LOJA2', 'coluna' => 'leitura_interno_2'],
        'rua_inhambu' => ['chave' => 'ULTIMO_WATIMETRO_CASA2', 'coluna' => 'leitura_interno'],
    ];

    private static function chaveGemini(): ?string
    {
        return Banco::chaveGemini();
    }

    /**
     * De qual relógio da Av. Brasil é uma leitura: 'loja2' (watímetro do Fernando)
     * ou 'casa03' (Tuya). Relógio só anda para frente, então vale o que tem a
     * última leitura logo abaixo do número novo.
     */
    public static function relogioDaAvBrasil(float $valor, ?array $ultima): ?string
    {
        $base = energia_base_anterior($ultima);
        $folga = [];
        if ($base['interno2_ref'] !== null && $valor >= $base['interno2_ref']) {
            $folga['loja2'] = $valor - $base['interno2_ref'];
        }
        if ($base['interno_ref'] !== null && $valor >= $base['interno_ref']) {
            $folga['casa03'] = $valor - $base['interno_ref'];
        }
        if (!$folga) {
            return null;
        }
        asort($folga);
        return (string) array_key_first($folga);
    }

    /** Valor do relógio já usado no último rateio gravado deste imóvel, ou null. */
    public static function relogioUsadoNoRateio(string $local): ?float
    {
        $cfg = self::RELOGIO_POR_FOTO[$local] ?? null;
        $ant = $cfg ? Banco::ultimaEnergiaBruta($local) : null;
        $v = $ant[$cfg['coluna'] ?? ''] ?? null;
        return $v !== null && $v !== '' ? (float) $v : null;
    }

    /**
     * Confere a leitura nova de um relógio antes de guardá-la.
     *
     * Relógio de energia só anda para frente. Uma leitura menor que a última
     * conhecida é foto errada (outro medidor, dígito mal lido) — e, guardada,
     * entraria calada no próximo rateio.
     *
     * @return string|null mensagem de recusa, ou null quando está tudo certo
     */
    public static function conferirRelogioNovo(string $local, float $nova): ?string
    {
        $cfg = self::RELOGIO_POR_FOTO[$local] ?? null;
        if ($cfg === null) {
            return null;
        }
        $refs = array_filter([
            Banco::leituraFoto($cfg['chave'])['valor'] ?? null,
            self::relogioUsadoNoRateio($local),
        ], fn($v) => $v !== null);
        if (!$refs) {
            return null;
        }
        $anterior = max($refs);
        if ($nova < $anterior) {
            return 'A leitura ' . fmt_num($nova, 2) . ' kWh é menor que a última registrada ('
                . fmt_num($anterior, 2) . " kWh). Relógio não anda para trás — confira a foto e mande de novo.\n\n"
                . 'Não guardei nada.';
        }
        return null;
    }

    /**
     * Leitura do relógio por foto que pode entrar no rateio deste mês.
     *
     * Antes, a última foto valia para sempre: se ninguém mandasse uma nova, o
     * rateio seguinte reaproveitava a do mês passado e a unidade saía com
     * consumo zero sem aviso. Agora uma foto que não passou da leitura já usada
     * no último rateio é tratada como velha e fica de fora.
     *
     * @return array{valor: ?float, aviso: ?string}
     */
    public static function relogioParaRateio(string $local, string $rotulo): array
    {
        $cfg = self::RELOGIO_POR_FOTO[$local] ?? null;
        $foto = $cfg ? Banco::leituraFoto($cfg['chave']) : null;
        if ($foto === null) {
            return ['valor' => null, 'aviso' => null];
        }
        $usado = self::relogioUsadoNoRateio($local);
        if ($usado !== null && $foto['valor'] <= $usado) {
            $quando = $foto['em'] ? ' (foto de ' . fmt_data_br($foto['em']) . ')' : '';
            return ['valor' => null, 'aviso' => "A última foto do relógio da {$rotulo} — "
                . fmt_num($foto['valor'], 2) . " kWh{$quando} — já entrou no rateio anterior. Peça uma foto nova."];
        }
        return ['valor' => $foto['valor'], 'aviso' => null];
    }

    /**
     * @param array $fotos lista de ['papel' => string, 'data' => base64, 'mimeType' => string]
     * @return array{ok:bool, valores?:array, erro?:string}
     */
    public static function ler(string $local, array $fotos): array
    {
        if (!$fotos) {
            return ['ok' => false, 'erro' => 'Envie ao menos uma foto para eu ler.'];
        }
        $chave = self::chaveGemini();
        if ($chave === null) {
            return ['ok' => false, 'erro' => 'Não há chave ativa do Gemini. Cadastre uma no painel admin para usar a leitura por foto.'];
        }

        $ehAgua = false;
        foreach ($fotos as $f) {
            if (in_array($f['papel'] ?? '', self::PAPEIS_AGUA, true)) {
                $ehAgua = true;
                break;
            }
        }
        // o papel de cada foto diz qual prompt usar: água e energia têm regras distintas
        if ($ehAgua) {
            $prompt = self::promptAgua($fotos);
        } else {
            $prompt = self::promptEnergia($fotos, $local === 'av_brasil');
        }

        $parts = [['text' => $prompt]];
        foreach ($fotos as $f) {
            $parts[] = ['inlineData' => ['mimeType' => $f['mimeType'], 'data' => $f['data']]];
        }

        $corpo = json_encode([
            'contents' => [['parts' => $parts]],
            'generationConfig' => ['responseMimeType' => 'application/json'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $r = Gemini::gerarJson($chave, $corpo);
        if (!$r['ok']) {
            return ['ok' => false, 'erro' => 'Falha na leitura por IA: ' . $r['erro']];
        }

        $texto = Gemini::textoDoResultado($r['data']);
        $json = self::parsearJson($texto);
        if ($json === null) {
            return ['ok' => false, 'erro' => 'A IA respondeu fora do formato esperado. Tente uma foto mais nítida.'];
        }
        return ['ok' => true, 'valores' => $json];
    }

    /**
     * Diz o que a foto mostra, para o admin não precisar descrever uma a uma.
     *
     * Devolve enum fechado: o modelo não pode inventar categoria nova, e quando
     * não tem certeza ele devolve 'outro' e perguntamos. Hidrômetro volta como
     * caso à parte porque as três casas têm medidor igual — ninguém, nem o
     * modelo, consegue saber se é o H1 ou o H2 só olhando o número.
     *
     * @return array{ok:bool, papel:?string, rotulo:?string, erro?:string}
     */
    public static function classificar(string $base64, string $mime): array
    {
        $chave = self::chaveGemini();
        if ($chave === null) {
            return ['ok' => false, 'papel' => null, 'rotulo' => null,
                'erro' => 'Não há chave ativa do Gemini. Cadastre uma no painel admin para usar a leitura por foto.'];
        }

        $prompt = "Analise a imagem e classifique o que ela mostra.\n"
            . "Contexto: são fotos de contas e medidores de um condomínio brasileiro.\n\n"
            . "Responda APENAS o JSON, sem markdown.\n\n"
            . "Valores possíveis para 'tipo':\n"
            . "- 'fatura_agua': fatura da CESAN / conta de água\n"
            . "- 'fatura_energia': fatura de luz / EDP\n"
            . "- 'h1': hidrômetro com etiqueta, marcação, fita ou anotação '01', '1', 'H1' ou 'Casa 1'\n"
            . "- 'h2': hidrômetro com etiqueta, marcação, fita ou anotação '02', '2', 'H2' ou 'Casa 2'\n"
            . "- 'h3': hidrômetro com etiqueta, marcação, fita ou anotação '03', '3', 'H3' ou 'Casa 3'\n"
            . "- 'hidrometro': hidrômetro analógico de água sem NENHUMA identificação de casa visível\n"
            . "- 'relogio': relógio interno, medidor digital/analógico de energia (ex: Nansen Lumen, display digital de kWh, watímetro)\n"
            . "- 'outro': qualquer outra coisa não relacionada.\n\n"
            . "Atenção especial: olhe atentamente para números anotados na carcaça, visor, tampa ou fita adesiva do hidrômetro antes de escolher 'hidrometro'.";

        $corpo = json_encode([
            'contents' => [['parts' => [
                ['text' => $prompt],
                ['inlineData' => ['mimeType' => $mime, 'data' => $base64]],
            ]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'tipo' => ['type' => 'STRING', 'enum' => ['fatura_agua', 'h1', 'h2', 'h3', 'hidrometro', 'fatura_energia', 'relogio', 'outro']],
                        'confianca' => ['type' => 'STRING', 'enum' => ['alta', 'media', 'baixa']],
                    ],
                ],
                'temperature' => 0,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $r = Gemini::gerarJson($chave, $corpo);
        if (!$r['ok']) {
            return ['ok' => false, 'papel' => null, 'rotulo' => null, 'erro' => $r['erro']];
        }
        $json = self::parsearJson(Gemini::textoDoResultado($r['data']));
        $tipo = (string) ($json['tipo'] ?? 'outro');
        $confianca = (string) ($json['confianca'] ?? 'baixa');

        $mapa = [
            'fatura_agua' => ['fatura', 'a fatura da CESAN'],
            'h1' => ['h1', 'o hidrômetro H1 (Casa 1)'],
            'h2' => ['h2', 'o hidrômetro H2 (Casa 2)'],
            'h3' => ['h3', 'o hidrômetro H3 (Casa 3)'],
            'fatura_energia' => ['fatura_energia', 'a fatura de energia'],
            'relogio' => ['interno', 'o relógio interno'],
            'watimetro' => ['interno', 'o watímetro'],
            'interno' => ['interno', 'o relógio interno'],
            'hidrometro' => ['hidrometro', 'um hidrômetro'],
        ];

        // confiança baixa não vale a pena arriscar: perguntamos
        if ($confianca === 'baixa' || !isset($mapa[$tipo])) {
            return ['ok' => false, 'papel' => null, 'rotulo' => null];
        }
        if ($tipo === 'hidrometro') {
            return ['ok' => false, 'papel' => 'hidrometro', 'rotulo' => $mapa[$tipo][1]];
        }
        return ['ok' => true, 'papel' => $mapa[$tipo][0], 'rotulo' => $mapa[$tipo][1]];
    }

    /**
     * Classifica todas as fotos de um álbum em uma única chamada de IA.
     *
     * Identifica em conjunto o que é fatura e o que é medidor individual (H1, H2, H3,
     * interno), garantindo que as imagens recebam papéis consistentes sem repetições.
     *
     * @param array $fotos lista de ['papel' => ?string, 'data' => base64, 'mimeType' => string, 'legenda' => string]
     * @return array fotos atualizadas com o campo 'papel' preenchido
     */
    public static function classificarAlbum(array $fotos): array
    {
        $chave = self::chaveGemini();
        if ($chave === null || !$fotos) {
            return $fotos;
        }

        $prompt = "Você é o assistente de um condomínio brasileiro que processa faturas e medidores.\n"
            . "O usuário enviou um conjunto de imagens juntas em um álbum.\n"
            . "Sua tarefa é analisar TODAS as imagens e identificar o papel de CADA UMA (IMAGEM 1, IMAGEM 2, etc.):\n\n"
            . "Papéis possíveis:\n"
            . "- \"fatura\": Fatura da CESAN (conta de água com consumo em m³, código de barras, logo CESAN)\n"
            . "- \"fatura_energia\": Fatura da EDP (conta de luz / energia elétrica com consumo em kWh, logo EDP)\n"
            . "- \"h1\": Hidrômetro da Casa 1 (medidor de água redondo com roletes pretos/vermelhos e indicação 01, 1, H1 ou Casa 1)\n"
            . "- \"h2\": Hidrômetro da Casa 2 (medidor de água redondo com indicação 02, 2, H2 ou Casa 2)\n"
            . "- \"h3\": Hidrômetro da Casa 3 (medidor de água redondo com indicação 03, 3, H3 ou Casa 3)\n"
            . "- \"interno\": Relógio interno, watímetro digital ou submedidor de energia (ex: display LCD de kWh, Nansen Lumen)\n"
            . "- \"hidrometro\": Hidrômetro de água sem identificação visível de qual casa pertence\n"
            . "- \"outro\": Imagem não relacionada\n\n"
            . "Regras para identificar os hidrômetros (Casa 1, Casa 2, Casa 3):\n"
            . "- Procure atentamente nos hidrômetros por adesivos, fita crepe, etiquetas ou anotações na carcaça/tampa com '01', '02', '03' ou '1', '2', '3'.\n"
            . "- Se houver 3 hidrômetros de água e algum não tiver etiqueta legível, deduza logicamente para preencher h1, h2 e h3 sem duplicar.\n\n"
            . "Retorne APENAS um JSON no formato:\n"
            . "{\n"
            . "  \"tipo_geral\": \"agua\" | \"energia\" | \"outro\",\n"
            . "  \"imagens\": [\n"
            . "    {\"indice\": 1, \"papel\": \"fatura\"},\n"
            . "    {\"indice\": 2, \"papel\": \"h1\"}\n"
            . "  ]\n"
            . "}";

        $parts = [['text' => $prompt]];
        $n = 1;
        foreach ($fotos as $f) {
            $parts[] = ['text' => "IMAGEM {$n}:"];
            $parts[] = ['inlineData' => ['mimeType' => $f['mimeType'], 'data' => $f['data']]];
            $n++;
        }

        $corpo = json_encode([
            'contents' => [['parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'temperature' => 0,
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $r = Gemini::gerarJson($chave, $corpo);
        if (!$r['ok']) {
            return $fotos;
        }

        $json = self::parsearJson(Gemini::textoDoResultado($r['data']));
        if (!$json || empty($json['imagens']) || !is_array($json['imagens'])) {
            return $fotos;
        }

        $mapaPapeis = [
            'fatura_agua' => 'fatura',
            'fatura_cesan' => 'fatura',
            'conta_agua' => 'fatura',
            'fatura' => 'fatura',
            'fatura_energia' => 'fatura_energia',
            'fatura_edp' => 'fatura_energia',
            'conta_energia' => 'fatura_energia',
            'h1' => 'h1',
            'h2' => 'h2',
            'h3' => 'h3',
            'interno' => 'interno',
            'relogio' => 'interno',
            'watimetro' => 'interno',
            'whatimetro' => 'interno',
            'submedidor' => 'interno',
        ];

        $classificados = [];
        foreach ($json['imagens'] as $i => $item) {
            $idx = isset($item['indice']) ? ((int) $item['indice']) - 1 : $i;
            $papelBruto = strtolower((string) ($item['papel'] ?? ''));
            $papelMapeado = $mapaPapeis[$papelBruto] ?? null;
            if ($papelMapeado !== null) {
                $classificados[$idx] = $papelMapeado;
            }
        }

        // Se houver hidrômetros sem número explícito, distribui entre h1, h2, h3 disponíveis
        $papeisUsados = array_values($classificados);
        $hidrosDisponiveis = array_values(array_diff(['h1', 'h2', 'h3'], $papeisUsados));

        foreach ($fotos as $idx => $f) {
            if (!empty($f['papel'])) {
                continue; // preserva papel que veio de legenda
            }
            if (isset($classificados[$idx])) {
                $fotos[$idx]['papel'] = $classificados[$idx];
            } else {
                $itemBruto = strtolower((string) ($json['imagens'][$idx]['papel'] ?? ''));
                if ($itemBruto === 'hidrometro' && !empty($hidrosDisponiveis)) {
                    $fotos[$idx]['papel'] = array_shift($hidrosDisponiveis);
                }
            }
        }

        return $fotos;
    }

    /**
     * Extrai o primeiro objeto JSON válido da resposta.
     *
     * O modelo às vezes envolta em ```json ou escreve uma frase antes. Em vez de
     * falhar, procuramos o primeiro { ... } fechado — mesma tolerância do
     * admin-painel.js e do limparEParsearJson do Gampo.
     */
    public static function parsearJson(?string $texto): ?array
    {
        if ($texto === null) {
            return null;
        }
        $s = trim(str_replace(['```json', '```'], '', $texto));
        $inicio = strpos($s, '{');
        $fim = strrpos($s, '}');
        if ($inicio === false || $fim === false || $fim <= $inicio) {
            return null;
        }
        $json = json_decode(substr($s, $inicio, $fim - $inicio + 1), true);
        return is_array($json) ? $json : null;
    }

    public static function promptAgua(array $fotos): string
    {
        $prompt = "Você é um especialista em OCR e extração de dados estruturados. Sua tarefa é processar imagens de faturas de água (CESAN) e fotos de hidrômetros para fins de gestão financeira.

### REGRAS RIGOROSAS DE EXTRAÇÃO:

1. **Fatura CESAN:**
   - **Valor Total:** Localize o valor no campo \"TOTAL A PAGAR\" ou \"VALOR DA FATURA\" (ex: 560.18). Salve em 'valor_total'.
   - **Leitura Atual (Mês Vigente):** Localize a **LEITURA ATUAL** no quadro de dados da fatura. É SEMPRE o número MAIOR da leitura do mês vigente (ex: 1806). Salve em 'leitura_atual'.
   - **Leitura Anterior (Mês Passado):** Localize a **LEITURA ANTERIOR** no quadro de dados da fatura. É o número MENOR (ex: 1772). Salve em 'leitura_anterior'.
   - **Data da Leitura / Apresentação:** Localize a data da leitura atual ou emissão da fatura (formatada como 'AAAA-MM-DD', ex: '2026-10-04'). Salve em 'data_leitura'.

2. **Hidrômetros (Fotos dos Medidores Individuais):**
   - Identifique APENAS os dígitos nos roletes de cor **PRETA**. Ignore totalmente os dígitos vermelhos/decimais.
   - **Remoção de Zeros Iniciais:** Se a sequência de roletes pretos for '0490', retorne '490'. Se for '0189', retorne '189'. Se for '0284', retorne '284'.
   - **NÃO INCLUA DÍGITOS VERMELHOS:** Os valores dos hidrômetros residenciais possuem de 3 a 4 dígitos inteiros no total. NUNCA adicione um dígito extra vindo de rolete vermelho (ex: NUNCA retorne '4910' se os pretos forem '0490' nem '1189' se forem '0189').

### INFORMAÇÃO DOS ARQUIVOS:
Você receberá as imagens na seguinte ordem exata:";

        $n = 1;
        foreach ($fotos as $f) {
            $papel = $f['papel'] ?? 'foto';
            $rotulo = [
                'fatura' => 'Fatura',
                'h1' => 'Hidrômetro com identificador \"h1\"',
                'h2' => 'Hidrômetro com identificador \"h2\"',
                'h3' => 'Hidrômetro com identificador \"h3\"',
            ][$papel] ?? ('Imagem ' . $papel);
            $prompt .= "\n- Imagem " . $n++ . ': ' . $rotulo;
        }

        return $prompt . '

### FORMATO DE SAÍDA:
Retorne os dados estritamente em formato JSON para integração de sistema:

{
  "fatura": {
    "valor_total": 560.18,
    "leitura_atual": 1806,
    "leitura_anterior": 1772,
    "data_leitura": "2026-10-04"
  },
  "medidores_individuais": [
    {
      "identificador": "h1",
      "leitura_processada": "490"
    }
  ]
}

### RESTRIÇÕES:
- Não adicione comentários, explicações ou texto introdutório fora do JSON.
- Se a imagem estiver ilegível, retorne "null" no campo correspondente.';
    }

    /** Prompt da energia — a ordem e o texto mudam conforme o medidor. */
    private static function promptEnergia(array $fotos, bool $avBrasil): string
    {
        $prompt = "Você é um robô de leitura de medidores e faturas de energia. Analise IMAGEM por IMAGEM estritamente nas regras abaixo e retorne APENAS um JSON limpo:\n\n";
        $formato = [];
        $n = 1;

        foreach ($fotos as $f) {
            $papel = $f['papel'] ?? '';
            if ($papel === 'fatura' || $papel === 'fatura_energia') {
                $prompt .= "IMAGEM {$n} [Fatura EDP]:\n"
                    . "- 'faturaTotal': Extraia o valor total a pagar em Reais (ex: no campo 'Total a Pagar').\n"
                    . "- 'leituraPadrao': Extraia o consumo total de energia em kWh faturado. Na seção 'EQUIPAMENTOS', confira 'Leitura Atual' menos 'Leitura Anterior' (ex: 6915 - 6633 = 282 kWh) ou verifique na tabela 'HIST. CONSUMO' no mês atual. Tenha atenção redobrada para não confundir o dígito 8 com 9 (ex: 282 e não 292). NUNCA use valores em Reais da 'COMPOSIÇÃO CONSUMO' (ex: 297,65 é valor financeiro em R$, NÃO é consumo!).\n"
                    . "- 'dataLeitura': Extraia a data da leitura ATUAL da fatura (procure em 'Datas de Leituras' na coluna 'Leitura atual', formato AAAA-MM-DD, ex: 04/11/2026 vira '2026-11-04'). NUNCA use a data da leitura anterior.\n"
                    . "- 'local': Verifique o endereço/UC. Se for Rua Inhambu/Novo Horizonte salve 'rua_inhambu'; se for Avenida Brasil/Praia de Carapebus salve 'av_brasil'.\n"
                    . "- 'iluminacaoPublica': No quadro de itens da fatura (Descrição / Valor), o valor em Reais da linha de contribuição de iluminação pública ('Cont. Ilum. Publ.', 'CIP', 'COSIP', 'Contrib. Ilum. Pública'). Ex: 34.98. Se não houver, 0.\n"
                    . "- 'multasJuros': Soma em Reais das linhas de multa, juros de mora e atualização monetária por atraso, se existirem. NÃO inclua tributos (ICMS, PIS, COFINS), bandeira tarifária, TUSD nem TE. Se não houver, 0.\n"
                    . "- 'vencimento': A data de VENCIMENTO da fatura (campo 'Vencimento', ao lado de 'Total a Pagar'), formato AAAA-MM-DD (ex: 16/12/2026 vira '2026-12-16'). NÃO confunda com a data de emissão nem com a previsão da próxima leitura. Se não achar, null.\n";
                $formato['iluminacaoPublica'] = 34.98;
                $formato['vencimento'] = '2026-12-16';
                $formato['multasJuros'] = 0;
                $formato['faturaTotal'] = 200.50;
                $formato['leituraPadrao'] = 250;
                $formato['local'] = $avBrasil ? 'av_brasil' : 'rua_inhambu';
                $formato['dataLeitura'] = '2026-11-04';
            } elseif ($papel === 'interno') {
                $prompt .= "IMAGEM {$n} [Relógio/Submedidor Interno]:\n"
                    . "- 'leituraInterno': Extraia TODOS os dígitos numéricos inteiros do display digital LCD (ex: se o display mostra '05202', salve 5202; se mostra '5019', salve 5019). O medidor Nansen Lumen MD NÃO tem casas decimais no display LCD. NUNCA use o número de série/código de barras gravado no plástico da carcaça (ex: 48299884). Se for app Tuya, extraia o valor do campo 'Total Ele'.\n";
                $formato['leituraInterno'] = 5000;
            }
            $n++;
        }

        return $prompt . "\nFORNEÇA EXATAMENTE O JSON ABAIXO (sem markdown e sem texto antes/depois) com os valores reais encontrados:\n"
            . json_encode($formato, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Corrige a resposta do OCR com base na leitura anterior do banco.
     *
     * É a continuidade que o painel faz: se a IA devolveu a leitura anterior como
     * se fosse a atual (números invertidos), trocamos. Isso evita um mês com
     * consumo negativo — o que a view SQL protege com GREATEST(0, ...), mascarando
     * o erro em vez de avisando.
     *
     * @return array{valores:array, avisos:array}
     */
    public static function corrigirAgua(array $valores): array
    {
        $avisos = [];
        $ant = Banco::ultimaAguaBruta();
        if (!$ant || empty($ant['leitura_cesan'])) {
            return ['valores' => $valores, 'avisos' => $avisos];
        }
        $dbAtual = (float) $ant['leitura_cesan'];

        $cesanAtual = (float) ($valores['fatura']['leitura_atual'] ?? $valores['fatura']['leitura_fatura'] ?? 0);
        $cesanAnterior = (float) ($valores['fatura']['leitura_anterior'] ?? 0);

        // números invertidos: o "atual" veio menor ou igual ao do banco
        if ($cesanAtual > 0 && $cesanAtual <= $dbAtual && $cesanAnterior > $dbAtual) {
            $valores['fatura']['leitura_atual'] = $cesanAnterior;
            $valores['fatura']['leitura_anterior'] = $cesanAtual;
            $avisos[] = 'Ajustei a leitura da CESAN: a fatura veio com atual e anterior invertidos.';
        } elseif ($cesanAnterior > 0 && $cesanAnterior != $dbAtual) {
            $avisos[] = 'A leitura anterior da fatura (' . fmt_num($cesanAnterior, 0)
                . ') difere da que está no banco (' . fmt_num($dbAtual, 0) . ').';
        }

        // limpa cada hidrômetro com a referência da coluna correspondente
        $mapa = ['h1' => 'leitura_h1', 'h2' => 'leitura_h2', 'h3' => 'leitura_h3'];
        foreach ($valores['medidores_individuais'] ?? [] as $i => $med) {
            $id = strtolower((string) ($med['identificador'] ?? ''));
            if (!isset($mapa[$id]) || !isset($med['leitura_processada'])) {
                continue;
            }
            $limpo = sanitizar_hidro($med['leitura_processada'], $ant[$mapa[$id]] ?? null);
            if ($limpo === '') {
                unset($valores['medidores_individuais'][$i]);
                continue;
            }
            $valores['medidores_individuais'][$i]['leitura_processada'] = $limpo;
        }

        return ['valores' => $valores, 'avisos' => $avisos];
    }

    /**
     * Lê o que der da água nas fotos: fatura, hidrômetros, ou os dois.
     *
     * Devolve só o que foi lido com valor — nada de zero no lugar do que faltou.
     * Antes, uma foto só da fatura virava pendência com H1, H2 e H3 em 0 e o
     * rateio jogava a conta inteira em "Serviço/Comum". Quem junta as partes
     * (inclusive de envios diferentes) é o handler, com Pendencia::aguaJuntar().
     *
     * @return array{ok:bool, parcial?:array, avisos?:array, erro?:string}
     */
    public static function lerAgua(array $fotos): array
    {
        $r = self::ler('agua', $fotos);
        if (!$r['ok']) {
            return ['ok' => false, 'erro' => $r['erro']];
        }
        $corrigido = self::corrigirAgua($r['valores']);
        $v = $corrigido['valores'];
        $parcial = [];

        $fatura = $v['fatura'] ?? [];
        $cesan = (float) ($fatura['leitura_atual'] ?? $fatura['leitura_fatura'] ?? 0);
        if ($cesan > 0) {
            $parcial['cesan'] = $cesan;
            $data = fmt_data_iso($fatura['data_leitura'] ?? null);
            if ($data) {
                $parcial['data'] = $data;
            }
        }
        $valor = (float) ($fatura['valor_total'] ?? 0);
        if ($valor > 0) {
            $parcial['fatura'] = $valor;
        }

        // hidrômetro só vale se veio foto de hidrômetro: com a fatura sozinha o
        // modelo às vezes "lê" um número que não está em foto nenhuma
        $temHidrometro = false;
        foreach ($fotos as $f) {
            if (in_array($f['papel'] ?? '', ['h1', 'h2', 'h3', 'hidrometro'], true)) {
                $temHidrometro = true;
            }
        }
        if ($temHidrometro) {
            foreach ($v['medidores_individuais'] ?? [] as $med) {
                $id = strtolower((string) ($med['identificador'] ?? ''));
                if (!in_array($id, ['h1', 'h2', 'h3'], true)) {
                    continue;
                }
                $lido = sanitizar_hidro($med['leitura_processada'] ?? '', null);
                if ($lido !== '' && (float) $lido > 0) {
                    $parcial[$id] = (float) $lido;
                }
            }
        }

        return ['ok' => true, 'parcial' => $parcial, 'avisos' => $corrigido['avisos']];
    }

    /**
     * Monta a leitura de energia pronta para virar pendência.
     *
     * @param bool $travarLocal o remetente só tem um imóvel (a Loja 02 é só da Av.
     *   Brasil): o local não muda pelo que a IA achar do endereço — se ela
     *   discordar, vira aviso para o admin conferir.
     */
    public static function montarEnergia(string $local, array $fotos, ?string $data = null, bool $travarLocal = false): array
    {
        $local = $local === 'av_brasil' ? 'av_brasil' : 'rua_inhambu';
        $r = self::ler($local, $fotos);
        if (!$r['ok']) {
            return ['ok' => false, 'erro' => $r['erro']];
        }
        $v = $r['valores'];
        $avisos = [];

        // Se a fatura EDP indicou o local exato (Av. Brasil vs Rua Inhambu), respeita
        $localLido = $v['local'] ?? null;
        if (in_array($localLido, ['av_brasil', 'rua_inhambu'], true) && $localLido !== $local) {
            if ($travarLocal) {
                $avisos[] = 'O endereço da fatura parece ser da ' . energia_config($localLido)['rotulo']
                    . ', mas quem enviou só tem a ' . energia_config($local)['rotulo'] . '. Confira se é a conta certa.';
            } else {
                $local = $localLido;
            }
        }
        if (empty($data) && !empty($v['dataLeitura'])) {
            $dataIso = fmt_data_iso($v['dataLeitura']);
            if ($dataIso) $data = $dataIso;
        }

        $ant = Banco::ultimaEnergiaBruta($local);
        $payload = [
            'data' => $data ?: fmt_hoje(),
            'local' => $local,
            'padrao' => (float) ($v['leituraPadrao'] ?? 0),
            'interno' => (float) ($v['leituraInterno'] ?? 0),
            'interno2' => null,
            'fatura' => (float) ($v['faturaTotal'] ?? 0),
            // só a Rua Inhambu divide a parte fixa (energia_config divide_fixo)
            'fixo' => $local === 'rua_inhambu'
                ? round((float) sanitizar_numero($v['iluminacaoPublica'] ?? 0) + (float) sanitizar_numero($v['multasJuros'] ?? 0), 2)
                : 0.0,
            'ref1' => energia_base_anterior($ant)['interno_ref'],
            'ref2' => null,
            // vencimento da fatura: vira a data da conta a pagar no Finpo (via Ganpo)
            'vencimento' => !empty($v['vencimento']) ? fmt_data_iso($v['vencimento']) : null,
            'origem' => 'foto',
            'avisos_ocr' => [],
        ];

        if ($local === 'av_brasil') {
            // A foto do relógio vale para o cálculo; o Tuya só confere
            // (energia_av_brasil_casa03). O relógio fotografado na Av. Brasil é o
            // da Loja 02: foto dele junto com a fatura vale mais que a guardada.
            // Se o número da foto segue a Casa 03 e não a Loja 02, é print do app
            // Tuya: não entra como Loja 02.
            $fotoLoja = $payload['interno'] > 0 ? $payload['interno'] : null;
            $payload['interno'] = 0.0;
            $lojaValor = null;
            if ($fotoLoja !== null && self::relogioDaAvBrasil($fotoLoja, $ant) === 'casa03') {
                $payload['avisos_ocr'][] = 'O número da foto (' . fmt_num($fotoLoja, 0)
                    . ') segue a Casa 03 (print do Tuya), não a Loja 02 — não usei como Loja 02.';
                $fotoLoja = null;
            }
            if ($fotoLoja !== null) {
                $recusa = self::conferirRelogioNovo('av_brasil', $fotoLoja);
                if ($recusa === null) {
                    $lojaValor = $fotoLoja;
                } else {
                    $payload['avisos_ocr'][] = 'Relógio da Loja 02 na foto: ' . $recusa;
                }
            }
            if ($lojaValor === null) {
                $watLoja = self::relogioParaRateio('av_brasil', 'Loja 02');
                $lojaValor = $watLoja['valor'];
                if ($watLoja['aviso']) {
                    $payload['avisos_ocr'][] = $watLoja['aviso'];
                }
            }
            $payload['interno2'] = $lojaValor;

            // Tuya da Casa 03 (Graça): sincroniza SEMPRE antes do rateio, para a
            // conferência ser do dia da conta e não a da última coleta automática.
            $sync = Pendencia::executarTuya([]);
            if (empty($sync['ok'])) {
                $payload['avisos_ocr'][] = 'O Tuya (Casa 03) não sincronizou agora — usei a última leitura guardada.';
            }
            $tuya = Banco::ultimoTuya($payload['data']);
            if ($tuya) {
                $payload['tuya_em'] = (string) $tuya['data_leitura'];
            }

            $base = energia_base_anterior($ant);
            $casa3 = energia_av_brasil_casa03(
                $payload['padrao'],
                $lojaValor,
                $base['interno2_ref'],
                $base['interno_ref'],
                $tuya ? (float) $tuya['valor_extraido'] : null
            );
            $payload['interno'] = $casa3['interno'];
            $payload['ref1'] = $casa3['ref1'];
            $payload['fonte_casa3'] = $casa3['fonte'];
            $payload['conferencia_tuya'] = $casa3['consumo_tuya'];
            $payload['avisos_ocr'] = array_merge($payload['avisos_ocr'], $casa3['avisos']);
        } elseif ($local === 'rua_inhambu') {
            if ($payload['interno'] <= 0) {
                $watCasa2 = self::relogioParaRateio('rua_inhambu', 'Casa 2');
                if ($watCasa2['valor'] !== null) {
                    $payload['interno'] = $watCasa2['valor'];
                }
                if ($watCasa2['aviso']) {
                    $payload['avisos_ocr'][] = $watCasa2['aviso'];
                }
            }
        }

        if ($payload['padrao'] <= 0) {
            return ['ok' => false, 'erro' => 'Não consegui ler o consumo total da fatura de energia. Foto mais nítida, por favor.'];
        }
        return ['ok' => true, 'payload' => $payload, 'avisos' => $avisos];
    }
}
