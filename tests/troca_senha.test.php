<?php
/**
 * /senha sem argumentos: a pessoa troca a própria senha pelo Telegram.
 *
 * O chat vinculado é a identidade; a senha chega em duas mensagens que o bot
 * apaga, e entre elas só o hash fica guardado.
 */

require __DIR__ . '/_apoio/ambiente.php';

$pdo = ambiente();
$pdo->tabelas['usuarios'] = [
    ['id' => 'u-adm', 'nome' => 'wellington', 'perfil' => 'admin', 'ativo' => 1, 'senha' => 'x', 'senha_alterada' => 0],
    ['id' => 'u-mar', 'nome' => 'maria', 'perfil' => 'admin', 'ativo' => 1, 'senha' => 'x', 'senha_alterada' => 0],
    ['id' => 'u-ros', 'nome' => 'rose', 'perfil' => 'casa1', 'ativo' => 1, 'senha' => 'velha', 'senha_alterada' => 0],
    ['id' => 'u-mir', 'nome' => 'mirian', 'perfil' => 'casa2', 'ativo' => 0, 'senha' => 'x', 'senha_alterada' => 0],
    ['id' => 'u-wel', 'nome' => 'wellington2', 'perfil' => 'casa2', 'ativo' => 1, 'senha' => 'x', 'senha_alterada' => 0],
];

putenv('TELEGRAM_BOT_TOKEN=teste');
$apagadas = [];
Http::$transporte = function ($url, $op) use (&$apagadas) {
    if (substr($url, -13) === 'deleteMessage') {
        $apagadas[] = json_decode($op['corpo'] ?? '{}', true)['message_id'] ?? null;
    }
    return ['status' => 200, 'corpo' => json_encode(['ok' => true, 'result' => true])];
};
$senhaDe = function (string $id) use ($pdo) {
    foreach ($pdo->tabelas['usuarios'] as $u) {
        if ($u['id'] === $id) {
            return $u;
        }
    }
    return null;
};

// ---- validação ----
igual(TrocaSenha::problema('abc', 'rose'), 'A senha precisa ter pelo menos 6 caracteres.', 'curta demais');
ok(TrocaSenha::problema(' abcdef', 'rose') !== null, 'espaço no começo');
ok(TrocaSenha::problema('/abcdef', 'rose') !== null, 'começar com / vira comando');
ok(TrocaSenha::problema('Rosemary', 'rosemary') !== null, 'igual ao usuário, sem ligar para maiúscula');
ok(TrocaSenha::problema(str_repeat('a', 73), 'rose') !== null, 'acima do limite do bcrypt');
igual(TrocaSenha::problema('casa um 2026', 'rose'), null, 'frase com espaço no meio serve');

// ---- chat sem vínculo ----
ok(strpos(TrocaSenha::iniciar(99), 'Vincule de novo') !== false, 'sem vínculo, não começa');
igual(TrocaSenha::responder(99, 'qualquer', 1), null, 'sem troca em andamento, o texto segue o fluxo normal');

// ---- chat antigo, perfil com uma pessoa só: descobre e marca ----
Banco::vincularChat(10, 1, 'Rose', 'casa1');
ok(strpos(TrocaSenha::iniciar(10), 'Rose') !== false, 'começa a troca para a Rose');
igual($pdo->tabelas['telegram_chats'][0]['usuario_id'], 'u-ros', 'o chat antigo fica marcado com o usuário');

igual(strpos(TrocaSenha::responder(10, 'abc', 501), 'pelo menos 6') !== false, true, 'recusa senha curta');
igual(Conversa::ler(10)['estado'], TrocaSenha::ESTADO, 'continua esperando a senha');
$r = TrocaSenha::responder(10, 'nova senha 1', 502);
ok(strpos($r, 'de novo') !== false, 'pede a confirmação');
$guardado = json_encode(Conversa::ler(10)['payload']);
ok(strpos($guardado, 'nova senha 1') === false, 'a senha não fica guardada na conversa, só o hash');

$r = TrocaSenha::responder(10, 'outra coisa', 503);
ok(strpos($r, 'não são iguais') !== false, 'confirmação diferente recomeça');
igual($senhaDe('u-ros')['senha'], 'velha', 'nada gravado ainda');

TrocaSenha::responder(10, 'nova senha 1', 504);
$r = TrocaSenha::responder(10, 'nova senha 1', 505);
ok(strpos($r, 'Senha trocada') !== false && strpos($r, '`rose`') !== false, 'confirma e mostra o usuário do painel');
ok(password_verify('nova senha 1', $senhaDe('u-ros')['senha']), 'grava o hash da senha nova');
igual($senhaDe('u-ros')['senha_alterada'], 1, 'deixa de ser senha provisória');
igual($pdo->sessoesEncerradas, ['u-ros'], 'derruba as sessões do painel da Rose');
igual(Conversa::ler(10)['estado'], null, 'conversa limpa');
igual($apagadas, [501, 502, 503, 504, 505], 'toda mensagem com senha foi apagada');

// ---- perfil com duas pessoas e chat antigo: não adivinha ----
Banco::vincularChat(20, 2, 'Maria', 'admin');
ok(strpos(TrocaSenha::iniciar(20), 'Vincule de novo') !== false, 'admin com duas pessoas, sem usuario_id: pede novo vínculo');

// ---- vinculado já sabendo quem é ----
Banco::vincularChat(20, 2, 'Maria', 'admin', 'u-mar');
ok(strpos(TrocaSenha::iniciar(20), 'Maria') !== false, 'com usuario_id, é a Maria e não o Wellington');
$r = TrocaSenha::responder(20, 'cancelar', 601);
ok(strpos($r, 'cancelada') !== false, 'cancelar desiste');
igual(Conversa::ler(20)['estado'], null, 'cancelar limpa a conversa');
igual($senhaDe('u-mar')['senha'], 'x', 'cancelar não muda nada');

// /senha como texto no meio da troca: é apagado e recusado, nunca ecoado
TrocaSenha::iniciar(20);
$apagadas = [];
$r = TrocaSenha::responder(20, '/minhaSenha9', 602);
ok(strpos($r, 'minhaSenha9') === false, 'texto com / no meio da troca não volta na resposta');
igual($apagadas, [602], 'e é apagado');

// cadastro desativado no meio da troca
foreach ($pdo->tabelas['usuarios'] as &$u) {
    if ($u['id'] === 'u-mar') {
        $u['ativo'] = 0;
    }
}
unset($u);
$r = TrocaSenha::responder(20, 'senha boa 123', 603);
ok(strpos($r, 'mudou') !== false, 'usuário desativado: não troca');
igual($senhaDe('u-mar')['senha'], 'x', 'desativado continua sem a senha nova');

// ---- convite grava quem é ----
$pdo->tabelas['telegram_chats'] = [];
Banco::vincularChat(30, 3, 'W', 'casa2', 'u-wel');
igual(Banco::usuarioDoChat(30)['nome'], 'wellington2', 'casa2 com Mirian inativa: é o Wellington');

encerrarTeste();
