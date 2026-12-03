<?php
/**
 * Troca da própria senha pelo Telegram (/senha sem argumentos).
 *
 * Quem entrou por convite nasceu com senha aleatória e não tem como entrar no
 * painel; quem quer trocar a senha não precisa pedir ao administrador.
 *
 * O chat vinculado já é a prova de identidade (é o mesmo que dá acesso aos
 * dados no bot). A senha nova vem em duas mensagens, que o bot apaga assim que
 * lê, para ela não ficar no histórico da conversa. Entre uma e outra fica
 * guardado só o hash, nunca a senha.
 */
class TrocaSenha
{
    public const ESTADO = 'nova_senha';
    public const MIN = 6;
    public const MAX = 72; // limite do bcrypt

    /**
     * Decide entre trocar a própria senha e redefinir a de outro usuário (admin).
     *
     * Devolve a resposta pronta quando trata da própria senha (incluindo
     * `/senha novasenha`), ou null quando o admin pediu para redefinir a de
     * outra pessoa (`/senha usuario novasenha`).
     */
    public static function tratarComando(int $chatId, string $comando, array $args, int $mensagemId, bool $ehAdmin): ?string
    {
        if ($args === []) {
            return self::iniciar($chatId);
        }
        if (in_array($comando, ['minhasenha', 'trocarsenha'], true) || !$ehAdmin) {
            return self::iniciar($chatId, implode(' ', $args), $mensagemId);
        }
        // Admin com 1 argumento: se não é nome de usuário, é a própria senha nova
        if (count($args) === 1 && !Banco::existeUsuario((string) $args[0])) {
            return self::iniciar($chatId, (string) $args[0], $mensagemId);
        }
        return null;
    }

    /** Resposta ao /senha sem argumentos (ou já com a nova senha na frente). */
    public static function iniciar(int $chatId, ?string $senhaInicial = null, int $mensagemId = 0): string
    {
        if ($senhaInicial !== null && $mensagemId > 0) {
            // a senha veio junto do comando na mesma mensagem — apaga logo
            Telegram::apagarMensagem($chatId, $mensagemId);
        }
        $u = Banco::usuarioDoChat($chatId);
        if ($u === null) {
            return "Não sei qual usuário do cadastro é este aparelho.\n\n"
                . "Vincule de novo com `/vincular seu_usuario sua_senha` e depois envie /senha.\n"
                . "Se não souber a senha, peça ao administrador um `/convite`.";
        }
        if ($senhaInicial !== null) {
            return self::processarPrimeiraSenha($chatId, $u, $senhaInicial, true);
        }
        Conversa::definir($chatId, self::ESTADO, ['usuario_id' => (string) $u['id'], 'passo' => 1]);
        return "🔐 *Trocar a senha de " . ucfirst((string) $u['nome']) . "*\n\n"
            . "Envie agora a nova senha, numa mensagem só (mínimo " . self::MIN . " caracteres).\n"
            . "Eu apago a sua mensagem assim que ler, para a senha não ficar na conversa.\n\n"
            . "Para desistir, envie *cancelar*.";
    }

    /**
     * Trata o texto quando o chat está no meio da troca. Devolve a resposta, ou
     * null quando a conversa não é de troca de senha (aí o texto segue o fluxo
     * normal do bot).
     */
    public static function responder(int $chatId, string $texto, int $mensagemId): ?string
    {
        $estado = Conversa::ler($chatId);
        if ($estado['estado'] !== self::ESTADO) {
            return null;
        }
        // a senha não pode ficar na conversa, mesmo se for recusada
        Telegram::apagarMensagem($chatId, $mensagemId);

        $limpo = strtolower(trim($texto));
        if (in_array($limpo, ['cancelar', 'cancela', 'desistir', '/cancelar'], true)) {
            Conversa::limpar($chatId);
            return 'Troca de senha cancelada. Nada mudou.';
        }

        $p = $estado['payload'];
        $usuarioId = (string) ($p['usuario_id'] ?? '');
        $u = Banco::usuarioDoChat($chatId);
        if ($u === null || (string) $u['id'] !== $usuarioId) {
            Conversa::limpar($chatId);
            return 'O cadastro deste aparelho mudou. Envie /senha de novo.';
        }

        if ((int) ($p['passo'] ?? 1) === 1) {
            return self::processarPrimeiraSenha($chatId, $u, $texto, false);
        }

        if (!password_verify($texto, (string) ($p['hash'] ?? ''))) {
            Conversa::definir($chatId, self::ESTADO, ['usuario_id' => $usuarioId, 'passo' => 1]);
            return "⚠️ As duas senhas não são iguais. Vamos de novo: envie a nova senha.";
        }

        Conversa::limpar($chatId);
        if (!Banco::trocarPropriaSenha($usuarioId, (string) $p['hash'])) {
            return 'Não consegui gravar a senha agora. Tente /senha de novo em instantes.';
        }
        return "✅ *Senha trocada.*\n\n"
            . "Para entrar no painel " . SITE_URL . " use:\n"
            . "• Usuário: `" . $u['nome'] . "`\n"
            . "• Senha: a que você acabou de criar\n\n"
            . "Se o painel estava aberto em algum aparelho, entre de novo por lá.";
    }

    /** Motivo de recusa da senha, ou null se ela serve. */
    public static function problema(string $senha, string $nomeUsuario): ?string
    {
        if (trim($senha) === '' || trim($senha) !== $senha) {
            return 'A senha não pode começar nem terminar com espaço.';
        }
        $tam = function_exists('mb_strlen') ? mb_strlen($senha) : strlen($senha);
        if ($tam < self::MIN) {
            return 'A senha precisa ter pelo menos ' . self::MIN . ' caracteres.';
        }
        if (strlen($senha) > self::MAX) {
            return 'A senha é longa demais (até ' . self::MAX . ' caracteres).';
        }
        if ($senha[0] === '/') {
            return 'A senha não pode começar com "/", porque o Telegram trata isso como comando.';
        }
        if (strtolower($senha) === strtolower(trim($nomeUsuario))) {
            return 'A senha não pode ser igual ao nome de usuário.';
        }
        return null;
    }

    /** Valida a primeira senha, guarda o hash e pede a confirmação. */
    private static function processarPrimeiraSenha(int $chatId, array $u, string $senha, bool $prefixoTitulo): string
    {
        $usuarioId = (string) $u['id'];
        $titulo = $prefixoTitulo ? "🔐 *Trocar a senha de " . ucfirst((string) $u['nome']) . "*\n\n" : '';
        $erro = self::problema($senha, (string) $u['nome']);
        if ($erro !== null) {
            if ($prefixoTitulo) {
                Conversa::definir($chatId, self::ESTADO, ['usuario_id' => $usuarioId, 'passo' => 1]);
            }
            return $titulo . "⚠️ {$erro}\n\nEnvie outra senha, ou *cancelar*.";
        }
        Conversa::definir($chatId, self::ESTADO, [
            'usuario_id' => $usuarioId,
            'passo' => 2,
            'hash' => Acesso::gerarHash($senha),
        ]);
        if ($prefixoTitulo) {
            return $titulo . "Apaguei a mensagem com a senha.\nAgora envie a mesma senha de novo, para confirmar (ou *cancelar*).";
        }
        return "Agora envie a mesma senha de novo, para confirmar.";
    }
}
