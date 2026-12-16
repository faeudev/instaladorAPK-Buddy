<?php
/**
 * Painel de Controle e Upload - Buddy APK Transfer (Premium Edition)
 * Lógica de backend isolada por AJAX + Interface Web moderna em Glassmorphism.
 */

// ----------------------------------------------------
// 1. CONFIGURAÇÕES & SEGURANÇA
// ----------------------------------------------------
session_start();

// A senha de acesso deve ser definida na variável de ambiente PAINEL_SENHA no servidor:
$senhaPainel = getenv('PAINEL_SENHA');
if (!$senhaPainel) {
    http_response_code(500);
    exit('Defina a variável PAINEL_SENHA no servidor.');
}
define('PAINEL_SENHA', $senhaPainel);
define('PAINEL_DIRETORIO', __DIR__);

// Função auxiliar para responder em JSON
function responderJSON($status, $mensagem, $dados = []) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge([
        'status' => $status ? 'sucesso' : 'erro',
        'mensagem' => $mensagem
    ], $dados), JSON_PRETTY_PRINT);
    exit;
}

// Validar se o nome da pasta (evento) é seguro (evita Directory Traversal)
function pastaEhSegura($pasta) {
    return preg_match('/^[a-zA-Z0-9_\-]+$/', $pasta);
}

// Validar se o arquivo APK é seguro (bloqueia traversal, exige extensão .apk)
function arquivoEhSeguro($arquivo) {
    // Bloqueia directory traversal
    if (strpos($arquivo, '..') !== false || strpos($arquivo, '/') !== false || strpos($arquivo, '\\') !== false) {
        return false;
    }
    // Deve terminar em .apk (case insensitive) e ter pelo menos 5 caracteres (x.apk)
    return preg_match('/\.[aA][pP][kK]$/', $arquivo) && strlen($arquivo) >= 5;
}

// Valida o novo nome do APK sem permitir caminhos ou conteúdo HTML.
function nomeApkRenomeadoEhSeguro($nome) {
    if (!is_string($nome) || strlen($nome) < 5 || strlen($nome) > 150 || $nome[0] === '.') {
        return false;
    }

    if (!arquivoEhSeguro($nome)) {
        return false;
    }

    return preg_match('/^[\p{L}\p{N} _\-.()]+\.apk$/iu', $nome) === 1;
}

// Retorna somente pastas de evento que sejam filhas diretas do painel.
function caminhoPastaEvento($pasta) {
    // Pastas antigas podem conter espaços, acentos ou pontos. Esses nomes são
    // permitidos desde que não tentem informar um caminho ou sair do painel.
    if (!is_string($pasta) || $pasta === '' || $pasta === '.' || $pasta === '..' ||
        strpos($pasta, "\0") !== false || strpos($pasta, '/') !== false || strpos($pasta, '\\') !== false) {
        return false;
    }

    $diretorioEvento = PAINEL_DIRETORIO . DIRECTORY_SEPARATOR . $pasta;

    // Não permite que um link simbólico redirecione a exclusão para fora do painel.
    if (is_link($diretorioEvento) || !is_dir($diretorioEvento)) {
        return false;
    }

    return $diretorioEvento;
}

// Valida o novo nome sem transformar o texto digitado pelo usuário.
function nomePastaRenomeadaEhSeguro($nome) {
    if (!is_string($nome) || $nome === '' || strlen($nome) > 100 || $nome[0] === '.') {
        return false;
    }

    // Letras Unicode, números, espaços e pontuação simples são permitidos.
    if (preg_match('/^[\p{L}\p{N} _\-.()]+$/u', $nome) !== 1) {
        return false;
    }

    $nomesReservados = ['android', 'ios', 'node_modules', '__tests__'];
    return !in_array(strtolower($nome), $nomesReservados, true);
}

// Remove todo o conteúdo da pasta, incluindo arquivos ocultos e subpastas.
function excluirConteudoPasta($diretorio, &$mensagemErro = '') {
    $itens = scandir($diretorio);
    if ($itens === false) {
        $mensagemErro = 'Não foi possível ler o conteúdo da pasta.';
        return false;
    }

    foreach ($itens as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }

        $caminho = $diretorio . DIRECTORY_SEPARATOR . $item;

        // Links são removidos sem seguir o destino apontado por eles.
        if (is_link($caminho) || is_file($caminho)) {
            if (!@unlink($caminho)) {
                $mensagemErro = 'Não foi possível excluir o arquivo "' . $item . '". Verifique as permissões do servidor.';
                return false;
            }
            continue;
        }

        if (is_dir($caminho)) {
            if (!excluirConteudoPasta($caminho, $mensagemErro) || !@rmdir($caminho)) {
                if ($mensagemErro === '') {
                    $mensagemErro = 'Não foi possível excluir a subpasta "' . $item . '".';
                }
                return false;
            }
        }
    }

    return true;
}

// ----------------------------------------------------
// 2. PROCESSAMENTO DE AÇÕES (BACKEND API)
// ----------------------------------------------------

// Logout
if (isset($_GET['logout'])) {
    unset($_SESSION['buddy_auth']);
    session_destroy();
    header('Location: painel.php');
    exit;
}

// Login
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'login') {
    $senha = isset($_POST['senha']) ? $_POST['senha'] : '';
    if ($senha === PAINEL_SENHA) {
        $_SESSION['buddy_auth'] = true;
        responderJSON(true, 'Autenticado com sucesso');
    } else {
        responderJSON(false, 'Senha incorreta');
    }
}

// Proteção das ações de API subsequentes
$autenticado = isset($_SESSION['buddy_auth']) && $_SESSION['buddy_auth'] === true;

if (isset($_POST['action']) || isset($_GET['api'])) {
    if (!$autenticado) {
        responderJSON(false, 'Não autenticado');
    }

    $action = isset($_POST['action']) ? $_POST['action'] : (isset($_GET['api']) ? $_GET['api'] : '');

    switch ($action) {

        // Listar pastas e arquivos
        case 'listar':
            $eventos = [];
            $pastas = glob(PAINEL_DIRETORIO . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR);
            $totalApks = 0;

            if ($pastas) {
                foreach ($pastas as $caminhoPasta) {
                    $pasta = basename($caminhoPasta);
                    if ($pasta === 'android' || $pasta === 'ios' || $pasta === 'node_modules' || $pasta === '__tests__') {
                        continue; // ignora pastas do React Native
                    }

                    $arquivos = glob($caminhoPasta . DIRECTORY_SEPARATOR . '*.{apk,APK}', GLOB_BRACE);
                    $lista_apks = [];

                    if (!empty($arquivos)) {
                        // Ordena por data (mais recente primeiro)
                        usort($arquivos, function($a, $b) {
                            return filemtime($b) - filemtime($a);
                        });

                        foreach ($arquivos as $arq) {
                            $nome = basename($arq);
                            $lista_apks[] = [
                                "nome" => $nome,
                                "data" => date("d/m/Y H:i", filemtime($arq)),
                                "tamanho" => round(filesize($arq) / (1024 * 1024), 2) . " MB"
                            ];
                            $totalApks++;
                        }
                    }

                    $eventos[] = [
                        "id" => $pasta,
                        "nome_evento" => ucwords(str_replace(['_', '-'], ' ', $pasta)),
                        "quantidade" => count($lista_apks),
                        "apks" => $lista_apks
                    ];
                }
            }
            responderJSON(true, 'Dados carregados', [
                'eventos' => $eventos,
                'total_pastas' => count($eventos),
                'total_apks' => $totalApks
            ]);
            break;

        // Criar nova pasta (evento)
        case 'criar_pasta':
            $nomeOriginal = isset($_POST['nome_pasta']) ? $_POST['nome_pasta'] : '';
            // Sanitiza o nome: remove acentos, caracteres especiais e substitui espaços por underscores
            $nomeLimpo = preg_replace('/[^a-zA-Z0-9_\-]/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nomeOriginal)));
            $nomeLimpo = preg_replace('/_+/', '_', trim($nomeLimpo, '_'));

            if (empty($nomeLimpo)) {
                responderJSON(false, 'Nome de pasta inválido.');
            }

            if (!pastaEhSegura($nomeLimpo)) {
                responderJSON(false, 'Nome de pasta inseguro para criação.');
            }

            $caminhoNovaPasta = PAINEL_DIRETORIO . DIRECTORY_SEPARATOR . $nomeLimpo;

            if (file_exists($caminhoNovaPasta) && is_dir($caminhoNovaPasta)) {
                responderJSON(false, 'Essa pasta já existe no servidor.');
            }

            if (mkdir($caminhoNovaPasta, 0755, true)) {
                responderJSON(true, 'Pasta criada com sucesso!', ['pasta' => $nomeLimpo]);
            } else {
                responderJSON(false, 'Falha ao criar a pasta no disco. Verifique as permissões.');
            }
            break;

        // Renomear Pasta (Evento)
        case 'renomear_pasta':
            $pastaAtual = isset($_POST['pasta_atual']) ? $_POST['pasta_atual'] : '';
            $novoNome = isset($_POST['novo_nome']) ? trim($_POST['novo_nome']) : '';
            $caminhoAtual = caminhoPastaEvento($pastaAtual);

            if ($caminhoAtual === false) {
                responderJSON(false, 'A pasta selecionada não foi encontrada no servidor. Sincronize o painel e tente novamente.');
            }

            if (!nomePastaRenomeadaEhSeguro($novoNome)) {
                responderJSON(false, 'Nome inválido. Use letras, números, espaços, hífen, ponto ou parênteses.');
            }

            if ($novoNome === $pastaAtual) {
                responderJSON(false, 'Digite um nome diferente do atual.');
            }

            $novoCaminho = PAINEL_DIRETORIO . DIRECTORY_SEPARATOR . $novoNome;
            if (file_exists($novoCaminho) || is_link($novoCaminho)) {
                responderJSON(false, 'Já existe uma pasta ou arquivo com esse nome.');
            }

            if (@rename($caminhoAtual, $novoCaminho)) {
                responderJSON(true, 'Pasta renomeada com sucesso!', ['pasta' => $novoNome]);
            } else {
                responderJSON(false, 'Não foi possível renomear a pasta. Verifique as permissões de escrita do servidor.');
            }
            break;

        // Upload de APK
        case 'upload':
            $pastaDestino = isset($_POST['pasta_destino']) ? $_POST['pasta_destino'] : '';
            $caminhoPastaDestino = caminhoPastaEvento($pastaDestino);

            if (empty($pastaDestino) || $caminhoPastaDestino === false) {
                responderJSON(false, 'Pasta de destino inválida ou inexistente.');
            }

            if (!isset($_FILES['apk_file']) || $_FILES['apk_file']['error'] !== UPLOAD_ERR_OK) {
                $erroUpload = isset($_FILES['apk_file']['error']) ? $_FILES['apk_file']['error'] : 'Nenhum arquivo enviado';
                responderJSON(false, "Erro no upload do arquivo. Código do erro: " . $erroUpload);
            }

            $nomeOriginal = $_FILES['apk_file']['name'];
            $extensao = strtolower(pathinfo($nomeOriginal, PATHINFO_EXTENSION));

            if ($extensao !== 'apk') {
                responderJSON(false, 'Tipo de arquivo inválido. Apenas arquivos .APK são permitidos.');
            }

            // Sanitizar nome do arquivo APK
            $nomeBase = pathinfo($nomeOriginal, PATHINFO_FILENAME);
            $nomeLimpo = preg_replace('/[^a-zA-Z0-9_\-.]/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nomeBase)));
            $nomeLimpo = preg_replace('/_+/', '_', trim($nomeLimpo, '_'));
            $nomeFinal = $nomeLimpo . '.apk';

            if (!arquivoEhSeguro($nomeFinal)) {
                responderJSON(false, 'Nome de arquivo de destino inseguro.');
            }

            $caminhoFinal = $caminhoPastaDestino . DIRECTORY_SEPARATOR . $nomeFinal;

            if (move_uploaded_file($_FILES['apk_file']['tmp_name'], $caminhoFinal)) {
                responderJSON(true, 'Upload realizado e APK disponível com sucesso!');
            } else {
                responderJSON(false, 'Erro ao mover o arquivo para a pasta final.');
            }
            break;

        // Renomear APK
        case 'renomear_arquivo':
            $pasta = isset($_POST['pasta']) ? $_POST['pasta'] : '';
            $arquivoAtual = isset($_POST['arquivo_atual']) ? $_POST['arquivo_atual'] : '';
            $novoNome = isset($_POST['novo_nome']) ? trim($_POST['novo_nome']) : '';
            $caminhoPasta = caminhoPastaEvento($pasta);

            if ($caminhoPasta === false) {
                responderJSON(false, 'A pasta selecionada não foi encontrada no servidor. Sincronize o painel e tente novamente.');
            }

            if (!arquivoEhSeguro($arquivoAtual)) {
                responderJSON(false, 'O nome atual do APK é inválido ou inseguro.');
            }

            $caminhoAtual = $caminhoPasta . DIRECTORY_SEPARATOR . $arquivoAtual;
            if (!is_file($caminhoAtual) || is_link($caminhoAtual)) {
                responderJSON(false, 'O APK selecionado não existe no servidor.');
            }

            if (!nomeApkRenomeadoEhSeguro($novoNome)) {
                responderJSON(false, 'Nome inválido. Mantenha a extensão .apk e use letras, números, espaços, hífen, ponto ou parênteses.');
            }

            if ($novoNome === $arquivoAtual) {
                responderJSON(false, 'Digite um nome diferente do atual.');
            }

            $novoCaminho = $caminhoPasta . DIRECTORY_SEPARATOR . $novoNome;
            if (file_exists($novoCaminho) || is_link($novoCaminho)) {
                responderJSON(false, 'Já existe um APK com esse nome nesta pasta.');
            }

            if (@rename($caminhoAtual, $novoCaminho)) {
                responderJSON(true, 'APK renomeado com sucesso!', ['arquivo' => $novoNome]);
            } else {
                responderJSON(false, 'Não foi possível renomear o APK. Verifique as permissões de escrita do servidor.');
            }
            break;

        // Deletar APK
        case 'deletar_arquivo':
            $pasta = isset($_POST['pasta']) ? $_POST['pasta'] : '';
            $arquivo = isset($_POST['arquivo']) ? $_POST['arquivo'] : '';
            $caminhoPasta = caminhoPastaEvento($pasta);

            if ($caminhoPasta === false) {
                responderJSON(false, 'A pasta selecionada não foi encontrada no servidor. Sincronize o painel e tente novamente.');
            }

            if (empty($arquivo) || !arquivoEhSeguro($arquivo)) {
                responderJSON(false, 'O nome do APK recebido é inválido ou inseguro.');
            }

            $caminho = $caminhoPasta . DIRECTORY_SEPARATOR . $arquivo;

            if (is_file($caminho) && !is_link($caminho)) {
                if (@unlink($caminho)) {
                    responderJSON(true, 'Arquivo removido com sucesso!');
                } else {
                    responderJSON(false, 'Falha ao excluir o arquivo. Verifique as permissões de escrita da pasta no servidor.');
                }
            } else {
                responderJSON(false, 'O arquivo especificado não existe.');
            }
            break;

        // Deletar Pasta (Evento)
        case 'deletar_pasta':
            $pasta = isset($_POST['pasta']) ? $_POST['pasta'] : '';
            $caminhoPasta = caminhoPastaEvento($pasta);

            if ($caminhoPasta === false) {
                responderJSON(false, 'A pasta selecionada não foi encontrada no servidor. Sincronize o painel e tente novamente.');
            }

            $mensagemErro = '';

            if (excluirConteudoPasta($caminhoPasta, $mensagemErro) && @rmdir($caminhoPasta)) {
                responderJSON(true, 'Pasta e todos os arquivos internos foram excluídos com sucesso!');
            } else {
                responderJSON(false, $mensagemErro ?: 'Erro ao remover a pasta física. Verifique as permissões do servidor.');
            }
            break;

        default:
            responderJSON(false, 'Ação desconhecida.');
            break;
    }
}
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Painel de APKs · Buddy APK Transfer</title>
    <!-- Google Fonts (mesmas fontes do app do robô) -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@500;600&family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

    <style>
        /* ====================================================
         * FUTUREMEDIA — PAINEL (Proposta A)
         * Mesma paleta e tipografia do app do robô.
         * ==================================================== */
        :root {
            --fundo: #001A33;
            --lateral: #00142A;
            --card: #0A2540;
            --card-hover: #0D2C4C;
            --campo: #001A33;
            --borda: rgba(255, 255, 255, 0.08);
            --borda-forte: rgba(255, 255, 255, 0.14);
            --texto: #F1F5F9;
            --texto-suave: #E2E8F0;
            --texto-claro: #CBD5E1;
            --texto-mudo: #94A3B8;
            --azul: #0077B3;
            --azul-hover: #0088CC;
            --azul-claro: #7CC8EE;
            --azul-tint: rgba(0, 139, 204, 0.16);
            --verde: #4ADE80;
            --verde-tint: rgba(74, 222, 128, 0.14);
            --vermelho: #FCA5A5;
            --vermelho-borda: rgba(248, 113, 113, 0.35);
            --vermelho-tint: rgba(248, 113, 113, 0.14);
            --vermelho-forte: #DC2626;
            --foco: 0 0 0 3px rgba(124, 200, 238, 0.45);
            --sombra: 0 24px 70px rgba(0, 7, 18, 0.45);
            --font-main: 'DM Sans', system-ui, -apple-system, sans-serif;
            --font-display: 'Outfit', 'DM Sans', system-ui, sans-serif;
        }

        *,
        *::before,
        *::after {
            box-sizing: border-box;
        }

        html {
            background: var(--fundo);
            color-scheme: dark;
        }

        body {
            margin: 0;
            min-height: 100vh;
            background: var(--fundo);
            color: var(--texto);
            font-family: var(--font-main);
            font-size: 15px;
            line-height: 1.5;
            scrollbar-color: rgba(148, 163, 184, 0.35) transparent;
        }

        h1, h2, h3, h4, p {
            margin: 0;
        }

        button,
        input,
        a {
            font: inherit;
        }

        button {
            cursor: pointer;
        }

        :where(button, input, a, [role="button"]):focus-visible {
            outline: none;
            box-shadow: var(--foco);
        }

        ::selection {
            color: #fff;
            background: rgba(0, 119, 179, 0.7);
        }

        .ui-icon {
            width: 18px;
            height: 18px;
            display: inline-block;
            flex: 0 0 auto;
            fill: none;
            stroke: currentColor;
            stroke-width: 1.8;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .rotulo {
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            color: var(--texto-mudo);
        }

        /* ---------- Botões ---------- */
        .btn,
        .btn-add-folder {
            min-height: 48px;
            padding: 0 22px;
            border: 0;
            border-radius: 12px;
            background: var(--azul);
            color: #fff;
            font-size: 15px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: background 160ms ease;
        }

        .btn:hover,
        .btn-add-folder:hover {
            background: var(--azul-hover);
        }

        .btn-secondary,
        .btn-rename-folder,
        .btn-rename-apk,
        .btn-logout {
            min-height: 44px;
            padding: 0 16px;
            border: 1px solid var(--borda-forte);
            border-radius: 12px;
            background: transparent;
            color: var(--texto-suave);
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: background 160ms ease, border-color 160ms ease;
        }

        .btn-secondary:hover,
        .btn-rename-folder:hover,
        .btn-rename-apk:hover,
        .btn-logout:hover {
            background: rgba(255, 255, 255, 0.06);
            border-color: rgba(255, 255, 255, 0.24);
        }

        .btn-delete-folder,
        .btn-delete-apk {
            min-height: 44px;
            padding: 0 16px;
            border: 1px solid var(--vermelho-borda);
            border-radius: 12px;
            background: transparent;
            color: var(--vermelho);
            font-size: 14px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            transition: background 160ms ease, border-color 160ms ease;
        }

        .btn-delete-folder:hover,
        .btn-delete-apk:hover {
            background: var(--vermelho-tint);
            border-color: rgba(248, 113, 113, 0.6);
        }

        .btn-delete-apk {
            width: 44px;
            padding: 0;
        }

        .btn-danger {
            min-height: 46px;
            padding: 0 20px;
            border: 0;
            border-radius: 12px;
            background: var(--vermelho-forte);
            color: #fff;
            font-size: 15px;
            font-weight: 700;
            transition: background 160ms ease;
        }

        .btn-danger:hover {
            background: #B91C1C;
        }

        /* ---------- Campos ---------- */
        .input-group {
            display: flex;
            flex-direction: column;
            gap: 8px;
            margin-bottom: 24px;
        }

        .input-group label {
            font-size: 14px;
            font-weight: 600;
            color: var(--texto-claro);
        }

        .input-field {
            width: 100%;
            min-height: 48px;
            padding: 0 14px;
            border: 1px solid var(--borda-forte);
            border-radius: 12px;
            background: var(--campo);
            color: var(--texto);
            font-size: 15px;
            transition: border-color 160ms ease;
        }

        .input-field::placeholder {
            color: #7B8DA3;
        }

        .input-field:focus {
            outline: none;
            border-color: var(--azul-claro);
            box-shadow: var(--foco);
        }

        /* ---------- Login ---------- */
        body.tela-login {
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 16px;
        }

        .login-card {
            width: 100%;
            max-width: 420px;
            padding: 40px 36px;
            border: 1px solid var(--borda);
            border-radius: 22px;
            background: var(--card);
            box-shadow: var(--sombra);
            animation: surgir 220ms ease-out;
        }

        .login-card .logo-icon {
            display: block;
            width: 190px;
            height: 27px;
            object-fit: contain;
            object-position: left center;
            margin-bottom: 22px;
        }

        .login-card h2 {
            font-family: var(--font-display);
            font-weight: 600;
            font-size: 28px;
            letter-spacing: -0.4px;
            margin-bottom: 6px;
        }

        .login-card > p {
            color: var(--texto-mudo);
            margin-bottom: 28px;
        }

        .login-card .btn {
            width: 100%;
            min-height: 50px;
            font-size: 16px;
        }

        /* ---------- Estrutura do painel ---------- */
        .app-container {
            min-height: 100vh;
            display: flex;
            flex-wrap: wrap;
        }

        .sidebar {
            flex: 1 1 280px;
            max-width: 100%;
            padding: 32px 22px 28px;
            background: var(--lateral);
            border-right: 1px solid rgba(255, 255, 255, 0.06);
            display: flex;
            flex-direction: column;
            gap: 26px;
        }

        .sidebar-marca {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .sidebar-marca .logo-icon {
            width: 170px;
            height: 24px;
            object-fit: contain;
            object-position: left center;
        }

        .sidebar-busca {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .campo-busca {
            position: relative;
        }

        .campo-busca .ui-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            width: 16px;
            height: 16px;
            transform: translateY(-50%);
            color: var(--texto-mudo);
            pointer-events: none;
        }

        .campo-busca .input-field {
            min-height: 44px;
            padding-left: 40px;
            background: var(--card);
            border-color: rgba(255, 255, 255, 0.10);
            font-size: 14px;
        }

        .folder-list {
            flex-grow: 1;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .folder-item {
            width: 100%;
            padding: 12px 14px;
            border: 1px solid transparent;
            border-radius: 12px;
            background: transparent;
            color: var(--texto-suave);
            text-align: left;
            display: flex;
            align-items: center;
            gap: 12px;
            transition: background 160ms ease;
        }

        .folder-item:hover {
            background: rgba(255, 255, 255, 0.04);
        }

        .folder-item.active {
            background: var(--card);
            border-color: rgba(124, 200, 238, 0.40);
            color: #fff;
        }

        .folder-icon {
            width: 36px;
            height: 36px;
            border-radius: 10px;
            background: var(--azul-tint);
            color: var(--azul-claro);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .folder-item.active .folder-icon {
            background: var(--azul);
            color: #fff;
        }

        .folder-info {
            display: flex;
            flex-direction: column;
            gap: 2px;
            min-width: 0;
        }

        .folder-name {
            font-size: 15px;
            font-weight: 600;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .folder-item.active .folder-name {
            font-weight: 700;
        }

        .folder-meta {
            font-size: 13px;
            color: var(--texto-mudo);
        }

        .folder-item.active .folder-meta {
            color: var(--texto-claro);
        }

        .lista-vazia {
            padding: 20px 4px;
            color: var(--texto-mudo);
            font-size: 14px;
        }

        .sidebar-rodape {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }

        .sidebar-stats {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 0 4px;
        }

        .sidebar-stats-texto {
            font-size: 14px;
            color: var(--texto-claro);
        }

        .sidebar-rodape .btn-logout {
            width: 100%;
        }

        /* ---------- Área de trabalho ---------- */
        .workspace {
            flex: 999 1 560px;
            min-width: 0;
            padding: 40px 44px 48px;
            display: flex;
            flex-direction: column;
        }

        #activeWorkspace {
            flex-direction: column;
            gap: 26px;
            animation: surgir 200ms ease-out;
        }

        .empty-state {
            width: min(560px, 100%);
            margin: auto;
            padding: 48px 40px;
            border: 1.5px dashed rgba(124, 200, 238, 0.30);
            border-radius: 20px;
            background: rgba(10, 37, 64, 0.6);
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            gap: 14px;
        }

        .empty-state-icon {
            width: 56px;
            height: 56px;
            border-radius: 16px;
            background: var(--azul-tint);
            color: var(--azul-claro);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .empty-state-icon .ui-icon {
            width: 28px;
            height: 28px;
        }

        .empty-state h3 {
            font-family: var(--font-display);
            font-weight: 600;
            font-size: 22px;
        }

        .empty-state p {
            color: var(--texto-mudo);
            line-height: 1.6;
        }

        .workspace-header {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
        }

        .workspace-title {
            display: flex;
            flex-direction: column;
            gap: 6px;
            min-width: 0;
        }

        .trilha {
            font-size: 14px;
            color: var(--texto-mudo);
        }

        .trilha strong {
            font-weight: 400;
            color: var(--texto-claro);
        }

        .workspace-title h2 {
            font-family: var(--font-display);
            font-weight: 600;
            font-size: 34px;
            line-height: 1.15;
            letter-spacing: -0.5px;
            overflow-wrap: anywhere;
        }

        #activeFolderKey {
            font-size: 15px;
            color: var(--texto-mudo);
        }

        #activeFolderKey code {
            font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
            font-size: 14px;
            color: var(--texto-claro);
        }

        .workspace-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }

        /* ---------- Upload ---------- */
        .upload-zone {
            padding: 22px 24px;
            border: 1.5px dashed rgba(124, 200, 238, 0.45);
            border-radius: 18px;
            background: rgba(0, 139, 204, 0.08);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 18px;
            cursor: pointer;
            transition: background 160ms ease, border-color 160ms ease;
        }

        .upload-zone:hover {
            background: rgba(0, 139, 204, 0.12);
        }

        .upload-zone.dragover {
            border-style: solid;
            border-color: var(--azul-claro);
            background: rgba(0, 139, 204, 0.20);
        }

        .upload-icon {
            width: 52px;
            height: 52px;
            border-radius: 14px;
            background: var(--azul-tint);
            color: var(--azul-claro);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .upload-icon .ui-icon {
            width: 26px;
            height: 26px;
        }

        .upload-textos {
            flex: 1 1 260px;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .upload-textos h4 {
            font-size: 17px;
            font-weight: 600;
        }

        .upload-textos p {
            font-size: 14px;
            color: var(--texto-mudo);
        }

        .upload-botao {
            pointer-events: none;
        }

        .file-input {
            display: none;
        }

        /* ---------- Lista de APKs ---------- */
        .apks-section {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .apks-section-title {
            margin-bottom: 4px;
        }

        .apk-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .apk-card,
        .upload-progress-container {
            min-height: 84px;
            padding: 16px 20px;
            border: 1px solid var(--borda);
            border-radius: 18px;
            background: var(--card);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 18px;
            transition: background 160ms ease, border-color 160ms ease;
        }

        .apk-card:hover {
            background: var(--card-hover);
        }

        .upload-progress-container {
            display: none;
            border-color: rgba(124, 200, 238, 0.35);
        }

        .apk-badge {
            width: 48px;
            height: 48px;
            border-radius: 14px;
            background: rgba(148, 163, 184, 0.12);
            color: var(--texto-mudo);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .apk-badge .ui-icon {
            width: 24px;
            height: 24px;
        }

        .apk-badge.recente {
            background: rgba(74, 222, 128, 0.12);
            color: var(--verde);
        }

        .apk-badge.enviando {
            background: var(--azul-tint);
            color: var(--azul-claro);
        }

        .apk-meta {
            flex: 1 1 300px;
            min-width: 0;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .apk-name {
            font-size: 16px;
            font-weight: 600;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .apk-sub {
            font-size: 13px;
            color: var(--texto-mudo);
        }

        .etiqueta {
            padding: 6px 12px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 700;
            white-space: nowrap;
        }

        .etiqueta-verde {
            background: var(--verde-tint);
            color: var(--verde);
        }

        .etiqueta-azul {
            background: rgba(51, 169, 224, 0.16);
            color: #7DD3FC;
        }

        .apk-card-actions {
            display: flex;
            gap: 8px;
        }

        .progress-bar-bg {
            height: 6px;
            max-width: 460px;
            border-radius: 3px;
            background: rgba(255, 255, 255, 0.10);
            overflow: hidden;
        }

        .progress-bar-fill {
            width: 0;
            height: 100%;
            border-radius: 3px;
            background: #33A9E0;
            transition: width 200ms ease;
        }

        .apk-lista-vazia {
            padding: 36px 20px;
            border: 1.5px dashed var(--borda-forte);
            border-radius: 18px;
            color: var(--texto-mudo);
            text-align: center;
        }

        /* ---------- Modais ---------- */
        .modal-overlay {
            position: fixed;
            inset: 0;
            z-index: 50;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 16px;
            background: rgba(0, 8, 20, 0.72);
        }

        .modal-card {
            width: 100%;
            max-width: 460px;
            padding: 28px;
            border: 1px solid var(--borda-forte);
            border-radius: 20px;
            background: var(--card);
            box-shadow: var(--sombra);
            display: flex;
            flex-direction: column;
            gap: 10px;
            animation: aparecer 180ms ease-out;
        }

        .modal-card.perigo {
            border-color: rgba(248, 113, 113, 0.30);
        }

        .modal-icone {
            width: 52px;
            height: 52px;
            margin-bottom: 10px;
            border-radius: 14px;
            background: var(--vermelho-tint);
            color: var(--vermelho);
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .modal-icone .ui-icon {
            width: 26px;
            height: 26px;
        }

        .modal-card h3 {
            font-family: var(--font-display);
            font-weight: 600;
            font-size: 24px;
        }

        .modal-card p {
            color: var(--texto-claro);
            line-height: 1.55;
        }

        .modal-card p strong {
            color: #fff;
            overflow-wrap: anywhere;
        }

        .modal-card p.modal-nota {
            font-size: 14px;
            color: var(--texto-mudo);
        }

        .modal-card .input-group {
            margin: 14px 0 4px;
        }

        .modal-actions {
            margin-top: 12px;
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 10px;
        }

        .modal-actions .btn {
            min-height: 46px;
            padding: 0 20px;
        }

        /* ---------- Avisos (toast) ---------- */
        .toast-container {
            position: fixed;
            top: 18px;
            right: 18px;
            z-index: 100;
            display: flex;
            flex-direction: column;
            gap: 8px;
            pointer-events: none;
        }

        .toast {
            min-width: 280px;
            max-width: min(420px, calc(100vw - 36px));
            padding: 14px 16px;
            border: 1px solid var(--borda-forte);
            border-radius: 14px;
            background: var(--card);
            color: var(--texto);
            box-shadow: 0 12px 32px rgba(0, 7, 18, 0.4);
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 12px;
            pointer-events: auto;
            animation: toastIn 180ms ease-out;
        }

        .toast > span {
            display: flex;
        }

        .toast.success .ui-icon {
            color: var(--verde);
        }

        .toast.error {
            border-color: var(--vermelho-borda);
        }

        .toast.error .ui-icon {
            color: var(--vermelho);
        }

        /* ---------- Animações ---------- */
        @keyframes surgir {
            from { opacity: 0; transform: translateY(6px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes aparecer {
            from { opacity: 0; transform: scale(0.98); }
            to { opacity: 1; transform: scale(1); }
        }

        @keyframes toastIn {
            from { opacity: 0; transform: translateX(14px); }
            to { opacity: 1; transform: translateX(0); }
        }

        /* Usada pelo JS para esconder o toast */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateX(14px); }
            to { opacity: 1; transform: translateX(0); }
        }

        /* ---------- Responsividade ---------- */
        @media (min-width: 900px) {
            .sidebar {
                position: sticky;
                top: 0;
                height: 100vh;
                overflow-y: auto;
            }
        }

        @media (max-width: 899px) {
            .sidebar {
                border-right: 0;
                border-bottom: 1px solid rgba(255, 255, 255, 0.06);
                padding: 24px 16px;
            }

            .folder-list {
                max-height: 300px;
                overflow-y: auto;
            }

            .workspace {
                padding: 28px 16px 40px;
            }

            .workspace-title h2 {
                font-size: 28px;
            }
        }

        @media (max-width: 560px) {
            .login-card {
                padding: 32px 24px;
            }

            .apk-card-actions,
            .workspace-actions {
                width: 100%;
            }

            .btn-rename-apk,
            .btn-rename-folder,
            .btn-delete-folder {
                flex: 1;
            }

            .modal-actions > * {
                flex: 1 1 100%;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *,
            *::before,
            *::after {
                animation: none !important;
                transition: none !important;
            }
        }
    </style>
</head>
<body class="<?php echo $autenticado ? 'tela-painel' : 'tela-login'; ?>">

    <!-- Container do Toast -->
    <div class="toast-container" id="toastContainer" aria-live="polite" aria-atomic="true"></div>

    <?php if (!$autenticado): ?>

    <!-- 1. TELA DE LOGIN -->
    <div class="login-card" id="loginCard">
        <img src="./fmLogo.png" alt="Futuremedia" class="logo-icon">
        <h2>Painel de APKs</h2>
        <p>Gerencie os aplicativos enviados aos robôs de evento.</p>

        <form id="loginForm">
            <div class="input-group">
                <label for="senha">Senha do painel</label>
                <input type="password" id="senha" name="senha" class="input-field" placeholder="Digite a senha" required autofocus autocomplete="current-password">
            </div>

            <button type="submit" class="btn">Entrar</button>
        </form>
    </div>

    <script>
        document.getElementById('loginForm').addEventListener('submit', async function(e) {
            e.preventDefault();
            const senha = document.getElementById('senha').value;

            try {
                const formData = new FormData();
                formData.append('action', 'login');
                formData.append('senha', senha);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });

                const data = await res.json();

                if (data.status === 'sucesso') {
                    showToast('Acesso autorizado! Carregando...', 'success');
                    setTimeout(() => {
                        window.location.reload();
                    }, 800);
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (err) {
                showToast('Erro de comunicação com o servidor.', 'error');
            }
        });

        // Função de Toast básica para tela de login
        function showToast(mensagem, tipo = 'success') {
            const container = document.getElementById('toastContainer');
            const toast = document.createElement('div');
            toast.className = `toast ${tipo}`;
            const toastIcon = tipo === 'success'
                ? '<svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>'
                : '<svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m7 7 10 10M17 7 7 17"/></svg>';
            toast.innerHTML = `
                <span>${toastIcon}</span>
                <div>${mensagem}</div>
            `;
            container.appendChild(toast);
            setTimeout(() => {
                toast.style.animation = 'fadeIn 0.3s reverse forwards';
                setTimeout(() => toast.remove(), 300);
            }, 3000);
        }
    </script>

    <?php else: ?>

    <!-- 2. PAINEL DE CONTROLE COMPLETO -->
    <div class="app-container">

        <!-- Lateral -->
        <aside class="sidebar" aria-label="Navegação de eventos">
            <div class="sidebar-marca">
                <img src="./fmLogo.png" alt="Futuremedia" class="logo-icon">
                <span class="rotulo">Buddy APK Transfer · Painel</span>
            </div>

            <button type="button" class="btn-add-folder" onclick="abrirModalPasta()">
                <svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>Novo evento
            </button>

            <div class="sidebar-busca">
                <label for="buscaEvento" class="rotulo">Eventos</label>
                <div class="campo-busca">
                    <svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="6.5"/><path d="m16 16 4 4"/></svg>
                    <input type="search" id="buscaEvento" class="input-field" placeholder="Buscar evento" autocomplete="off">
                </div>
            </div>

            <nav class="folder-list" id="folderList" aria-label="Pastas de eventos">
                <!-- Gerado por JS -->
            </nav>

            <div class="sidebar-rodape">
                <div class="sidebar-stats">
                    <span class="rotulo">No servidor</span>
                    <span class="sidebar-stats-texto"><strong id="statPastas">0</strong> eventos · <strong id="statApks">0</strong> APKs<span id="statTamanho"></span></span>
                </div>
                <a href="painel.php?logout=1" class="btn-logout"><svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M10 17l5-5-5-5M15 12H3M15 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4"/></svg>Sair do painel</a>
            </div>
        </aside>

        <!-- Área de Trabalho (Workspace) -->
        <main class="workspace" id="workspace">

            <!-- Estado Inicial Vazio -->
            <div class="empty-state" id="emptyState">
                <span class="empty-state-icon" aria-hidden="true"><svg class="ui-icon" viewBox="0 0 24 24"><path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/></svg></span>
                <h3>Escolha um evento</h3>
                <p>Selecione um evento na lateral para enviar e gerenciar os APKs, ou crie um novo evento.</p>
            </div>

            <!-- Conteúdo Dinâmico do Evento Selecionado -->
            <div id="activeWorkspace" style="display: none;">

                <!-- Topo do Workspace -->
                <div class="workspace-header">
                    <div class="workspace-title">
                        <span class="trilha">Eventos / <strong id="activeFolderTrilha">Evento</strong></span>
                        <h2 id="activeFolderName">Nome do Evento</h2>
                        <span id="activeFolderKey">Chave física da pasta</span>
                    </div>
                    <div class="workspace-actions">
                        <button type="button" class="btn-rename-folder" onclick="abrirModalRenomearPasta()"><svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m4 16-.8 4.8L8 20l11-11-4-4L4 16Z"/><path d="m13.5 6.5 4 4"/></svg>Renomear</button>
                        <button type="button" class="btn-delete-folder" onclick="confirmarExcluirPasta()"><svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/></svg>Excluir evento</button>
                    </div>
                </div>

                <!-- Dropzone / Upload Area -->
                <div class="upload-zone" id="dropzone" role="button" tabindex="0" aria-label="Selecionar um arquivo APK para upload" onclick="document.getElementById('fileInput').click()">
                    <span class="upload-icon" aria-hidden="true"><svg class="ui-icon" viewBox="0 0 24 24"><path d="M12 16V4M7 9l5-5 5 5M5 15v4a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-4"/></svg></span>
                    <div class="upload-textos">
                        <h4>Arraste um APK para enviar a <span id="uploadEventName">este evento</span></h4>
                        <p>Somente arquivos .apk · o mais recente aparece primeiro no robô</p>
                    </div>
                    <span class="btn upload-botao" aria-hidden="true">Selecionar arquivo</span>
                    <input type="file" id="fileInput" class="file-input" accept=".apk">
                </div>

                <!-- Lista de APKs existentes na pasta -->
                <section class="apks-section" aria-labelledby="tituloApks">
                    <h3 class="apks-section-title rotulo" id="tituloApks">APKs neste evento</h3>

                    <!-- Upload em andamento -->
                    <div class="upload-progress-container" id="progressContainer" role="status" aria-live="polite">
                        <span class="apk-badge enviando" aria-hidden="true"><svg class="ui-icon" viewBox="0 0 24 24"><path d="M12 20V9M7 14l5-5 5 5M5 4h14"/></svg></span>
                        <div class="apk-meta">
                            <span class="apk-name" id="progressFileName">uploading_file.apk</span>
                            <div class="progress-bar-bg">
                                <div class="progress-bar-fill" id="progressBarFill"></div>
                            </div>
                            <span class="apk-sub" id="progressMeta">Iniciando…</span>
                        </div>
                        <span class="etiqueta etiqueta-azul" id="progressPercentage">0%</span>
                    </div>

                    <div class="apk-list" id="apkList">
                        <!-- Gerado dinamicamente -->
                    </div>
                </section>

            </div>

        </main>

    </div>

    <!-- 3. MODAIS & OVERLAYS -->

    <!-- Modal: Nova Pasta -->
    <div class="modal-overlay" id="modalPasta" role="dialog" aria-modal="true" aria-labelledby="modalPastaTitulo">
        <div class="modal-card">
            <h3 id="modalPastaTitulo">Novo evento</h3>
            <p>O painel cria uma pasta para o evento, onde os APKs enviados ficarão disponíveis para os robôs.</p>

            <div class="input-group">
                <label for="nomePastaInput">Nome do evento</label>
                <input type="text" id="nomePastaInput" class="input-field" placeholder="Ex: Evento Corporativo Nestlé" required>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn-secondary" onclick="fecharModalPasta()">Cancelar</button>
                <button type="button" class="btn" onclick="salvarNovaPasta()">Criar evento</button>
            </div>
        </div>
    </div>

    <!-- Modal: Renomear Pasta -->
    <div class="modal-overlay" id="modalRenomearPasta" role="dialog" aria-modal="true" aria-labelledby="modalRenomearPastaTitulo">
        <div class="modal-card">
            <h3 id="modalRenomearPastaTitulo">Renomear evento</h3>
            <p>Todos os APKs do evento são mantidos.</p>

            <div class="input-group">
                <label for="novoNomePastaInput">Novo nome</label>
                <input type="text" id="novoNomePastaInput" class="input-field" maxlength="100" placeholder="Ex: Evento Corporativo 2026" required>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn-secondary" onclick="fecharModalRenomearPasta()">Cancelar</button>
                <button type="button" class="btn" onclick="renomearPastaAtiva()">Salvar nome</button>
            </div>
        </div>
    </div>

    <!-- Modal: Confirmação Exclusão Pasta -->
    <div class="modal-overlay" id="modalExcluirPasta" role="dialog" aria-modal="true" aria-labelledby="modalExcluirPastaTitulo">
        <div class="modal-card perigo">
            <span class="modal-icone" aria-hidden="true"><svg class="ui-icon" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/></svg></span>
            <h3 id="modalExcluirPastaTitulo">Excluir este evento?</h3>
            <p>O evento <strong id="deleteFolderNameText">evento</strong> e <strong>todos</strong> os APKs dentro dele serão apagados do servidor. Essa ação não pode ser desfeita.</p>
            <p class="modal-nota">Isso não desinstala os apps dos robôs que já os instalaram.</p>

            <div class="modal-actions">
                <button type="button" class="btn-secondary" onclick="fecharModalExcluirPasta()">Cancelar</button>
                <button type="button" class="btn-danger" onclick="excluirPastaAtiva()">Excluir evento</button>
            </div>
        </div>
    </div>

    <!-- Modal: Renomear APK -->
    <div class="modal-overlay" id="modalRenomearApk" role="dialog" aria-modal="true" aria-labelledby="modalRenomearApkTitulo">
        <div class="modal-card">
            <h3 id="modalRenomearApkTitulo">Renomear APK</h3>
            <p>Mantenha a extensão <strong>.apk</strong> no final do nome.</p>

            <div class="input-group">
                <label for="novoNomeApkInput">Novo nome do APK</label>
                <input type="text" id="novoNomeApkInput" class="input-field" maxlength="150" placeholder="Ex: App de Foto - Evento 2026.apk" required>
            </div>

            <div class="modal-actions">
                <button type="button" class="btn-secondary" onclick="fecharModalRenomearApk()">Cancelar</button>
                <button type="button" class="btn" onclick="renomearApkAtivo()">Salvar nome</button>
            </div>
        </div>
    </div>

    <!-- Modal: Confirmação Exclusão APK -->
    <div class="modal-overlay" id="modalExcluirApk" role="dialog" aria-modal="true" aria-labelledby="modalExcluirApkTitulo">
        <div class="modal-card perigo">
            <span class="modal-icone" aria-hidden="true"><svg class="ui-icon" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/></svg></span>
            <h3 id="modalExcluirApkTitulo">Excluir este APK?</h3>
            <p><strong id="deleteApkNameText">nome.apk</strong> será removido do evento <strong id="deleteApkEventText">evento</strong> e deixará de aparecer nos robôs na próxima sincronização.</p>
            <p class="modal-nota">Isso não desinstala o app dos robôs que já o instalaram.</p>

            <div class="modal-actions">
                <button type="button" class="btn-secondary" onclick="fecharModalExcluirApk()">Cancelar</button>
                <button type="button" class="btn-danger" id="confirmDeleteApkBtn">Excluir APK</button>
            </div>
        </div>
    </div>

    <!-- JS do Painel -->
    <script>
        let pastaSelecionada = null; // Guarda o ID da pasta ativa
        let dadosCarregados = null;  // Guarda os dados brutos recebidos da API

        function iconeUi(tipo) {
            const icones = {
                pasta: '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
                pacote: '<path d="M4 7l8-4 8 4v10l-8 4-8-4z"/><path d="M4 7l8 4 8-4M12 11v10"/>',
                editar: '<path d="m4 16-.8 4.8L8 20l11-11-4-4L4 16Z"/><path d="m13.5 6.5 4 4"/>',
                excluir: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13"/>',
                sucesso: '<path d="m5 12 4 4L19 6"/>',
                erro: '<path d="m7 7 10 10M17 7 7 17"/>'
            };
            return `<svg class="ui-icon" viewBox="0 0 24 24" aria-hidden="true">${icones[tipo] || ''}</svg>`;
        }

        // Evita que nomes de pastas/arquivos sejam interpretados como HTML
        function escaparHtml(texto) {
            return String(texto)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        // "66.71 MB" -> 66.71
        function tamanhoEmMB(tamanho) {
            return parseFloat(tamanho) || 0;
        }

        function formatarMB(mb) {
            return `${mb.toFixed(1).replace('.', ',')} MB`;
        }

        function formatarTamanho(tamanho) {
            return String(tamanho).replace('.', ',');
        }

        function plural(qtd, singular, pluralTexto) {
            return `${qtd} ${qtd === 1 ? singular : pluralTexto}`;
        }

        // Ao carregar a página
        window.addEventListener('DOMContentLoaded', () => {
            carregarDados();
            configurarDragAndDrop();

            // Listener do Input File
            document.getElementById('fileInput').addEventListener('change', (e) => {
                if (e.target.files.length > 0) {
                    processarUpload(e.target.files[0]);
                }
            });

            document.getElementById('dropzone').addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    document.getElementById('fileInput').click();
                }
            });

            // Filtro da lista de eventos
            document.getElementById('buscaEvento').addEventListener('input', renderizarPastas);
        });

        // Chamar a API e renderizar dados
        async function carregarDados() {
            try {
                const res = await fetch('painel.php?api=listar');
                const data = await res.json();

                if (data.status === 'sucesso') {
                    dadosCarregados = data.eventos;

                    // Atualizar estatísticas da lateral
                    const totalMB = dadosCarregados.reduce((soma, pasta) =>
                        soma + pasta.apks.reduce((s, apk) => s + tamanhoEmMB(apk.tamanho), 0), 0);
                    document.getElementById('statPastas').innerText = data.total_pastas;
                    document.getElementById('statApks').innerText = data.total_apks;
                    document.getElementById('statTamanho').innerText = totalMB > 0 ? ` · ${formatarMB(totalMB)}` : '';

                    renderizarPastas();

                    // Se tínhamos uma pasta selecionada antes, atualiza o conteúdo dela
                    if (pastaSelecionada) {
                        selecionarPasta(pastaSelecionada);
                    }
                } else {
                    showToast('Erro ao carregar dados do servidor.', 'error');
                }
            } catch (err) {
                showToast('Erro de conexão com a API.', 'error');
            }
        }

        // Renderizar a lista de pastas no menu lateral
        function renderizarPastas() {
            const list = document.getElementById('folderList');
            list.innerHTML = '';

            if (!dadosCarregados) return;

            if (dadosCarregados.length === 0) {
                list.innerHTML = '<div class="lista-vazia">Nenhum evento criado ainda.</div>';
                return;
            }

            const termo = document.getElementById('buscaEvento').value.trim().toLowerCase();
            const visiveis = termo
                ? dadosCarregados.filter(f => f.nome_evento.toLowerCase().includes(termo) || f.id.toLowerCase().includes(termo))
                : dadosCarregados;

            if (visiveis.length === 0) {
                list.innerHTML = '<div class="lista-vazia">Nenhum evento encontrado.</div>';
                return;
            }

            visiveis.forEach(folder => {
                const ativo = pastaSelecionada === folder.id;
                const item = document.createElement('button');
                item.type = 'button';
                item.className = `folder-item ${ativo ? 'active' : ''}`;
                item.setAttribute('aria-pressed', ativo ? 'true' : 'false');
                item.onclick = () => selecionarPasta(folder.id);

                // APKs vêm ordenados do mais recente para o mais antigo
                const ultimaData = folder.apks.length > 0 ? folder.apks[0].data.slice(0, 5) : '';
                const meta = plural(folder.quantidade, 'APK', 'APKs') + (ultimaData ? ` · atualizado ${ultimaData}` : '');
                const nome = escaparHtml(folder.nome_evento);

                item.innerHTML = `
                    <span class="folder-icon" aria-hidden="true">${iconeUi('pasta')}</span>
                    <span class="folder-info">
                        <span class="folder-name" title="${nome}">${nome}</span>
                        <span class="folder-meta">${meta}</span>
                    </span>
                `;
                list.appendChild(item);
            });
        }

        // Selecionar uma pasta para gerenciar no Workspace
        function selecionarPasta(id) {
            pastaSelecionada = id;

            // Achar correspondente
            const pastaObj = dadosCarregados.find(f => f.id === id);
            if (!pastaObj) return;

            // Ativa o estilo selecionado na barra lateral
            renderizarPastas();

            // Alternar visibilidade
            document.getElementById('emptyState').style.display = 'none';
            document.getElementById('activeWorkspace').style.display = 'flex';

            // Preencher dados
            const totalMB = pastaObj.apks.reduce((s, apk) => s + tamanhoEmMB(apk.tamanho), 0);
            document.getElementById('activeFolderTrilha').innerText = pastaObj.nome_evento;
            document.getElementById('activeFolderName').innerText = pastaObj.nome_evento;
            document.getElementById('activeFolderKey').innerHTML =
                `${plural(pastaObj.apks.length, 'APK', 'APKs')} · ${formatarMB(totalMB)} · pasta <code>/${escaparHtml(pastaObj.id)}</code>`;
            document.getElementById('uploadEventName').innerText = pastaObj.nome_evento;

            // Renderizar APKs internos
            renderizarApks(pastaObj.apks);
        }

        // Renderizar a lista de arquivos APK na pasta selecionada
        function renderizarApks(apks) {
            const list = document.getElementById('apkList');
            list.innerHTML = '';

            if (apks.length === 0) {
                list.innerHTML = '<div class="apk-lista-vazia">Nenhum APK neste evento ainda. Envie o primeiro pela área acima.</div>';
                return;
            }

            apks.forEach((file, indice) => {
                const card = document.createElement('div');
                card.className = 'apk-card';
                const nomeCodificado = encodeURIComponent(file.nome).replace(/'/g, '%27');
                const nome = escaparHtml(file.nome);
                // Só destaca o mais recente quando há mais de um APK para comparar
                const recente = indice === 0 && apks.length > 1;

                card.innerHTML = `
                    <span class="apk-badge ${recente ? 'recente' : ''}" aria-hidden="true">${iconeUi('pacote')}</span>
                    <div class="apk-meta">
                        <span class="apk-name" title="${nome}">${nome}</span>
                        <span class="apk-sub">${escaparHtml(formatarTamanho(file.tamanho))} · enviado em ${escaparHtml(file.data)}</span>
                    </div>
                    ${recente ? '<span class="etiqueta etiqueta-verde">Mais recente</span>' : ''}
                    <div class="apk-card-actions">
                        <button type="button" class="btn-rename-apk" onclick="abrirModalRenomearApk(decodeURIComponent('${nomeCodificado}'))">Renomear</button>
                        <button type="button" class="btn-delete-apk" onclick="confirmarExcluirApk(decodeURIComponent('${nomeCodificado}'))" aria-label="Excluir ${nome}" title="Excluir APK">${iconeUi('excluir')}</button>
                    </div>
                `;
                list.appendChild(card);
            });
        }

        // ----------------------------------------------------
        // LÓGICA DE UPLOAD COM PROGRESSO REAL
        // ----------------------------------------------------
        function configurarDragAndDrop() {
            const dropzone = document.getElementById('dropzone');

            ['dragenter', 'dragover'].forEach(eventName => {
                dropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    dropzone.classList.add('dragover');
                }, false);
            });

            ['dragleave', 'drop'].forEach(eventName => {
                dropzone.addEventListener(eventName, (e) => {
                    e.preventDefault();
                    dropzone.classList.remove('dragover');
                }, false);
            });

            dropzone.addEventListener('drop', (e) => {
                const dt = e.dataTransfer;
                const files = dt.files;

                if (files.length > 0) {
                    processarUpload(files[0]);
                }
            });
        }

        function processarUpload(file) {
            if (!pastaSelecionada) {
                showToast('Selecione uma pasta antes de enviar.', 'error');
                return;
            }

            // Validar extensão
            const ext = file.name.split('.').pop().toLowerCase();
            if (ext !== 'apk') {
                showToast('Apenas arquivos .APK são aceitos.', 'error');
                return;
            }

            // Preparar UI de Progresso
            const progressContainer = document.getElementById('progressContainer');
            const progressFileName = document.getElementById('progressFileName');
            const progressPercentage = document.getElementById('progressPercentage');
            const progressBarFill = document.getElementById('progressBarFill');
            const progressMeta = document.getElementById('progressMeta');

            progressFileName.innerText = file.name;
            progressPercentage.innerText = 'Enviando 0%';
            progressMeta.innerText = 'Iniciando…';
            progressBarFill.style.width = '0%';
            progressContainer.style.display = 'flex';

            // AJAX com XMLHttpRequest para rastrear progresso real de upload
            const xhr = new XMLHttpRequest();
            const formData = new FormData();

            formData.append('action', 'upload');
            formData.append('pasta_destino', pastaSelecionada);
            formData.append('apk_file', file);

            // Ouvinte de progresso de upload
            xhr.upload.addEventListener('progress', (e) => {
                if (e.lengthComputable) {
                    const percent = Math.round((e.loaded / e.total) * 100);
                    progressPercentage.innerText = `Enviando ${percent}%`;
                    progressBarFill.style.width = `${percent}%`;
                    progressMeta.innerText = `${formatarMB(e.loaded / 1048576)} de ${formatarMB(e.total / 1048576)}`;
                }
            });

            // Resposta concluída
            xhr.onreadystatechange = function() {
                if (xhr.readyState === XMLHttpRequest.DONE) {
                    progressContainer.style.display = 'none';
                    document.getElementById('fileInput').value = ''; // Limpar input

                    try {
                        const response = JSON.parse(xhr.responseText);
                        if (response.status === 'sucesso') {
                            showToast(response.mensagem, 'success');
                            carregarDados(); // Recarregar workspace e pasta
                        } else {
                            showToast(response.mensagem, 'error');
                        }
                    } catch (e) {
                        showToast('Resposta inválida do servidor ao processar o upload.', 'error');
                    }
                }
            };

            xhr.open('POST', 'painel.php', true);
            xhr.send(formData);
        }

        // ----------------------------------------------------
        // RENOMEAÇÃO E EXCLUSÃO DE ARQUIVO APK
        // ----------------------------------------------------
        async function lerRespostaJSON(res) {
            const respostaTexto = await res.text();
            let data;

            try {
                data = JSON.parse(respostaTexto);
            } catch (e) {
                throw new Error(respostaTexto.trim() || `Erro HTTP ${res.status}`);
            }

            if (!res.ok) {
                throw new Error(data.mensagem || `Erro HTTP ${res.status}`);
            }

            return data;
        }

        let apkParaRenomear = null;

        function abrirModalRenomearApk(nomeApk) {
            apkParaRenomear = nomeApk;
            const input = document.getElementById('novoNomeApkInput');
            input.value = nomeApk;
            document.getElementById('modalRenomearApk').style.display = 'flex';
            input.focus();
            input.select();
        }

        function fecharModalRenomearApk() {
            document.getElementById('modalRenomearApk').style.display = 'none';
            apkParaRenomear = null;
        }

        async function renomearApkAtivo() {
            if (!pastaSelecionada || !apkParaRenomear) return;

            const pastaAtual = pastaSelecionada;
            const arquivoAtual = apkParaRenomear;
            const novoNome = document.getElementById('novoNomeApkInput').value.trim();

            if (!novoNome) {
                showToast('Digite o novo nome do APK.', 'error');
                return;
            }

            if (!/\.apk$/i.test(novoNome)) {
                showToast('O novo nome precisa terminar com .apk.', 'error');
                return;
            }

            if (novoNome === arquivoAtual) {
                showToast('Digite um nome diferente do atual.', 'error');
                return;
            }

            fecharModalRenomearApk();

            try {
                const formData = new FormData();
                formData.append('action', 'renomear_arquivo');
                formData.append('pasta', pastaAtual);
                formData.append('arquivo_atual', arquivoAtual);
                formData.append('novo_nome', novoNome);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await lerRespostaJSON(res);

                if (data.status === 'sucesso') {
                    showToast(data.mensagem, 'success');
                    await carregarDados();
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (e) {
                showToast(`Erro ao renomear o APK: ${e.message}`, 'error');
            }
        }

        let apkParaDeletar = null;

        function confirmarExcluirApk(nomeApk) {
            apkParaDeletar = nomeApk;
            document.getElementById('deleteApkNameText').innerText = nomeApk;
            const pastaObj = dadosCarregados ? dadosCarregados.find(f => f.id === pastaSelecionada) : null;
            document.getElementById('deleteApkEventText').innerText = pastaObj ? pastaObj.nome_evento : pastaSelecionada;
            document.getElementById('modalExcluirApk').style.display = 'flex';

            // Setar ação no botão
            document.getElementById('confirmDeleteApkBtn').onclick = executarExcluirApk;
        }

        function fecharModalExcluirApk() {
            document.getElementById('modalExcluirApk').style.display = 'none';
            apkParaDeletar = null;
        }

        async function executarExcluirApk() {
            if (!pastaSelecionada || !apkParaDeletar) return;

            // Salva os valores ANTES de fechar o modal (que zera apkParaDeletar)
            const pastaParaDeletar = pastaSelecionada;
            const arquivoParaDeletar = apkParaDeletar;

            fecharModalExcluirApk();

            try {
                const formData = new FormData();
                formData.append('action', 'deletar_arquivo');
                formData.append('pasta', pastaParaDeletar);
                formData.append('arquivo', arquivoParaDeletar);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await lerRespostaJSON(res);

                if (data.status === 'sucesso') {
                    showToast(data.mensagem, 'success');
                    carregarDados();
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (e) {
                showToast(`Erro ao excluir o APK: ${e.message}`, 'error');
            }
        }

        // ----------------------------------------------------
        // CRIAÇÃO, RENOMEAÇÃO E EXCLUSÃO DE PASTAS
        // ----------------------------------------------------
        function abrirModalPasta() {
            document.getElementById('nomePastaInput').value = '';
            document.getElementById('modalPasta').style.display = 'flex';
            document.getElementById('nomePastaInput').focus();
        }

        function fecharModalPasta() {
            document.getElementById('modalPasta').style.display = 'none';
        }

        async function salvarNovaPasta() {
            const nomePasta = document.getElementById('nomePastaInput').value.trim();
            if (!nomePasta) {
                showToast('Por favor, insira o nome do evento.', 'error');
                return;
            }

            fecharModalPasta();

            try {
                const formData = new FormData();
                formData.append('action', 'criar_pasta');
                formData.append('nome_pasta', nomePasta);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();

                if (data.status === 'sucesso') {
                    showToast(data.mensagem, 'success');
                    pastaSelecionada = data.pasta; // Selecionar a nova pasta automaticamente
                    carregarDados();
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (e) {
                showToast('Erro ao criar a pasta no servidor.', 'error');
            }
        }

        function abrirModalRenomearPasta() {
            if (!pastaSelecionada) return;

            const input = document.getElementById('novoNomePastaInput');
            input.value = pastaSelecionada;
            document.getElementById('modalRenomearPasta').style.display = 'flex';
            input.focus();
            input.select();
        }

        function fecharModalRenomearPasta() {
            document.getElementById('modalRenomearPasta').style.display = 'none';
        }

        async function renomearPastaAtiva() {
            if (!pastaSelecionada) return;

            const pastaAtual = pastaSelecionada;
            const novoNome = document.getElementById('novoNomePastaInput').value.trim();

            if (!novoNome) {
                showToast('Digite o novo nome da pasta.', 'error');
                return;
            }

            if (novoNome === pastaAtual) {
                showToast('Digite um nome diferente do atual.', 'error');
                return;
            }

            fecharModalRenomearPasta();

            try {
                const formData = new FormData();
                formData.append('action', 'renomear_pasta');
                formData.append('pasta_atual', pastaAtual);
                formData.append('novo_nome', novoNome);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await lerRespostaJSON(res);

                if (data.status === 'sucesso') {
                    pastaSelecionada = data.pasta;
                    showToast(data.mensagem, 'success');
                    await carregarDados();
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (e) {
                showToast(`Erro ao renomear a pasta: ${e.message}`, 'error');
            }
        }

        function confirmarExcluirPasta() {
            if (!pastaSelecionada) return;
            const pastaObj = dadosCarregados ? dadosCarregados.find(f => f.id === pastaSelecionada) : null;
            document.getElementById('deleteFolderNameText').innerText = pastaObj ? pastaObj.nome_evento : pastaSelecionada;
            document.getElementById('modalExcluirPasta').style.display = 'flex';
        }

        function fecharModalExcluirPasta() {
            document.getElementById('modalExcluirPasta').style.display = 'none';
        }

        async function excluirPastaAtiva() {
            if (!pastaSelecionada) return;

            const pastaParaDeletar = pastaSelecionada;
            fecharModalExcluirPasta();

            try {
                const formData = new FormData();
                formData.append('action', 'deletar_pasta');
                formData.append('pasta', pastaParaDeletar);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await lerRespostaJSON(res);

                if (data.status === 'sucesso') {
                    showToast(data.mensagem, 'success');
                    pastaSelecionada = null; // Reseta seleção

                    // Voltar ao estado inicial vazio
                    document.getElementById('activeWorkspace').style.display = 'none';
                    document.getElementById('emptyState').style.display = 'flex';

                    carregarDados();
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (e) {
                showToast(`Erro ao excluir a pasta: ${e.message}`, 'error');
            }
        }

        // ----------------------------------------------------
        // UTILS: TOAST NOTIFICATIONS
        // ----------------------------------------------------
        function showToast(mensagem, tipo = 'success') {
            const container = document.getElementById('toastContainer');

            // Limita a exibição a no máximo 5 toasts simultâneos
            if (container.children.length >= 5) {
                container.removeChild(container.firstChild);
            }

            const toast = document.createElement('div');
            toast.className = `toast ${tipo}`;

            toast.innerHTML = `
                <span>${iconeUi(tipo === 'error' ? 'erro' : 'sucesso')}</span>
                <div>${mensagem}</div>
            `;

            container.appendChild(toast);

            // Animation fadeout após 3.5 segundos
            setTimeout(() => {
                toast.style.animation = 'fadeIn 0.3s reverse forwards';
                setTimeout(() => {
                    toast.remove();
                }, 300);
            }, 3500);
        }
    </script>
    <?php endif; ?>

</body>
</html>
