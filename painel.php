<?php
/**
 * Painel de Controle e Upload - Buddy APK Transfer (Premium Edition)
 * Lógica de backend isolada por AJAX + Interface Web moderna em Glassmorphism.
 */

// ----------------------------------------------------
// 1. CONFIGURAÇÕES & SEGURANÇA
// ----------------------------------------------------
session_start();

// Defina a sua senha de acesso ao painel aqui:
define('PAINEL_SENHA', 'admin123');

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
    $senha = $_POST['senha'] ?? '';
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

    $action = $_POST['action'] ?? $_GET['api'] ?? '';

    switch ($action) {
        
        // Listar pastas e arquivos
        case 'listar':
            $eventos = [];
            $pastas = glob('*', GLOB_ONLYDIR);
            $totalApks = 0;

            if ($pastas) {
                foreach ($pastas as $pasta) {
                    if ($pasta === 'android' || $pasta === 'ios' || $pasta === 'node_modules' || $pasta === '__tests__') {
                        continue; // ignora pastas do React Native
                    }
                    
                    $arquivos = glob($pasta . '/*.{apk,APK}', GLOB_BRACE);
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
            $nomeOriginal = $_POST['nome_pasta'] ?? '';
            // Sanitiza o nome: remove acentos, caracteres especiais e substitui espaços por underscores
            $nomeLimpo = preg_replace('/[^a-zA-Z0-9_\-]/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nomeOriginal)));
            $nomeLimpo = preg_replace('/_+/', '_', trim($nomeLimpo, '_'));

            if (empty($nomeLimpo)) {
                responderJSON(false, 'Nome de pasta inválido.');
            }

            if (!pastaEhSegura($nomeLimpo)) {
                responderJSON(false, 'Nome de pasta inseguro para criação.');
            }

            if (file_exists($nomeLimpo) && is_dir($nomeLimpo)) {
                responderJSON(false, 'Essa pasta já existe no servidor.');
            }

            if (mkdir($nomeLimpo, 0755, true)) {
                responderJSON(true, 'Pasta criada com sucesso!', ['pasta' => $nomeLimpo]);
            } else {
                responderJSON(false, 'Falha ao criar a pasta no disco. Verifique as permissões.');
            }
            break;

        // Upload de APK
        case 'upload':
            $pastaDestino = $_POST['pasta_destino'] ?? '';
            
            if (empty($pastaDestino) || !pastaEhSegura($pastaDestino) || !is_dir($pastaDestino)) {
                responderJSON(false, 'Pasta de destino inválida ou inexistente.');
            }

            if (!isset($_FILES['apk_file']) || $_FILES['apk_file']['error'] !== UPLOAD_ERR_OK) {
                $erroUpload = $_FILES['apk_file']['error'] ?? 'Nenhum arquivo enviado';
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

            $caminhoFinal = $pastaDestino . '/' . $nomeFinal;

            if (move_uploaded_file($_FILES['apk_file']['tmp_name'], $caminhoFinal)) {
                responderJSON(true, 'Upload realizado e APK disponível com sucesso!');
            } else {
                responderJSON(false, 'Erro ao mover o arquivo para a pasta final.');
            }
            break;

        // Deletar APK
        case 'deletar_arquivo':
            $pasta = $_POST['pasta'] ?? '';
            $arquivo = $_POST['arquivo'] ?? '';

            if (empty($pasta) || !pastaEhSegura($pasta) || empty($arquivo) || !arquivoEhSeguro($arquivo)) {
                responderJSON(false, 'Parâmetros de arquivo inválidos ou inseguros.');
            }

            $caminho = $pasta . '/' . $arquivo;

            if (file_exists($caminho)) {
                if (unlink($caminho)) {
                    responderJSON(true, 'Arquivo removido com sucesso!');
                } else {
                    responderJSON(false, 'Falha ao deletar o arquivo do servidor.');
                }
            } else {
                responderJSON(false, 'O arquivo especificado não existe.');
            }
            break;

        // Deletar Pasta (Evento)
        case 'deletar_pasta':
            $pasta = $_POST['pasta'] ?? '';

            if (empty($pasta) || !pastaEhSegura($pasta) || !is_dir($pasta)) {
                responderJSON(false, 'Pasta inválida ou inexistente.');
            }

            // Para segurança, vamos remover os arquivos dentro e depois a pasta
            $arquivos = glob($pasta . '/*');
            foreach ($arquivos as $arq) {
                if (is_file($arq)) {
                    unlink($arq);
                }
            }

            if (rmdir($pasta)) {
                responderJSON(true, 'Pasta e todos os arquivos internos foram excluídos com sucesso!');
            } else {
                responderJSON(false, 'Erro ao remover a pasta física do servidor.');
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
    <title>Painel Buddy APK Transfer - Controle Premium</title>
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    
    <style>
        :root {
            --bg-color: #174786;
            --glass-bg: #2e2f3596;
            --glass-border: rgba(255, 255, 255, 0.08);
            --glass-border-hover: rgba(255, 255, 255, 0.16);
            --text-primary: #ffffff;
            --text-secondary: #9aa0b9;
            --accent-primary: #174786;
            --accent-secondary: #008BCC;
            --accent-glow: rgb(11 239 7 / 20%);
            --success: #10b981;
            --danger: #ef4444;
            --font-main: 'Plus Jakarta Sans', sans-serif;
            --font-display: 'Outfit', sans-serif;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            user-select: none;
        }

        body {
            background-color: var(--bg-color);
            color: var(--text-primary);
            font-family: var(--font-main);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            overflow-x: hidden;
            position: relative;
        }

        /* Efeitos luminosos de fundo */
        .orb {
            position: absolute;
            width: 350px;
            height: 350px;
            border-radius: 50%;
            filter: blur(140px);
            z-index: 0;
            pointer-events: none;
            opacity: 0.45;
        }
        .orb-1 {
            background: var(--accent-primary);
            top: 10%;
            left: 15%;
        }
        .orb-2 {
            background: var(--accent-secondary);
            bottom: 10%;
            right: 15%;
        }

        /* Login Container */
        .login-card {
            background: var(--glass-bg);
            border: 1px solid var(--glass-border);
            backdrop-filter: blur(25px) saturate(180%);
            -webkit-backdrop-filter: blur(25px) saturate(180%);
            border-radius: 24px;
            padding: 40px 30px;
            width: 100%;
            max-width: 420px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.4);
            text-align: center;
            z-index: 10;
            animation: fadeIn 0.6s ease-out;
        }

        .login-logo {
            font-size: 3rem;
            margin-bottom: 15px;
            display: inline-block;
            animation: float 3s ease-in-out infinite;
        }

        .login-card h2 {
            font-family: var(--font-display);
            font-weight: 700;
            font-size: 1.8rem;
            margin-bottom: 8px;
            background: linear-gradient(135deg, var(--text-primary) 30%, var(--text-secondary));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .login-card p {
            color: var(--text-secondary);
            font-size: 0.9rem;
            margin-bottom: 30px;
        }

        .input-group {
            margin-bottom: 20px;
            text-align: left;
            position: relative;
        }

        .input-group label {
            display: block;
            font-size: 0.8rem;
            color: var(--text-secondary);
            margin-bottom: 8px;
            text-transform: uppercase;
            letter-spacing: 1px;
            font-weight: 600;
        }

        .input-field {
            width: 100%;
            padding: 14px 20px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid var(--glass-border);
            border-radius: 12px;
            color: var(--text-primary);
            font-size: 1rem;
            outline: none;
            transition: all 0.3s ease;
        }

        .input-field:focus {
            border-color: var(--accent-primary);
            background: rgba(255, 255, 255, 0.69);
            box-shadow: 0 0 15px var(--accent-glow);
        }

        .btn {
            width: 100%;
            padding: 14px;
            background: white;
            border: none;
            border-radius: 12px;
            color: #174786;
            font-size: 1rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.3s ease;
            font-family: var(--font-main);
            box-shadow: 0 4px 15px rgba(0, 174, 255, 0.3);
        }

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgb(0, 174, 255);
            filter: brightness(1.1);
        }

        .btn:active {
            transform: translateY(1px);
        }

        /* ----------------------------------------------------
         * DASHBOARD PRINCIPAL
         * ---------------------------------------------------- */
        .app-container {
            width: 92%;
            max-width: 1240px;
            min-height: 85vh;
            background: var(--glass-bg);
            border: 1px solid var(--glass-border);
            backdrop-filter: blur(25px) saturate(180%);
            -webkit-backdrop-filter: blur(25px) saturate(180%);
            border-radius: 28px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.5);
            z-index: 10;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            animation: fadeIn 0.8s ease-out;
            margin: 40px 0;
        }

        /* Header */
        header {
            padding: 24px 35px;
            border-bottom: 1px solid var(--glass-border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            background: rgba(0, 0, 0, 0.15);
        }

        .logo-area {
            display: flexbox;
            align-items: center;
            gap: 15px;
            width: 50%;
        }

        .logo-icon {
            width: 46%;
            height: auto;
        }

        .logo-text h1 {
            font-family: var(--font-display);
            font-weight: 800;
            font-size: 1.4rem;
            letter-spacing: -0.5px;
            background: linear-gradient(135deg, #fff, #9198e5);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .logo-text span {
            font-size: 0.75rem;
            color: var(--text-secondary);
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: 1px;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .stats-badge {
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--glass-border);
            padding: 8px 16px;
            border-radius: 100px;
            font-size: 0.85rem;
            color: var(--text-secondary);
            display: flex;
            align-items: center;
            gap: 8px;

        }

        .stats-badge strong {
            color: var(--text-primary);
        }

        .btn-logout {
            background: rgba(239, 68, 68, 0.1);
            border: 1px solid rgba(239, 68, 68, 0.2);
            color: var(--danger);
            padding: 8px 16px;
            border-radius: 100px;
            font-size: 0.85rem;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.3s ease;
            cursor: pointer;
        }

        .btn-logout:hover {
            background: var(--danger);
            color: var(--text-primary);
            box-shadow: 0 0 15px rgba(239, 68, 68, 0.3);
        }

        /* Layout Grid */
        .main-layout {
            display: grid;
            grid-template-columns: 320px 1fr;
            flex-grow: 1;
            min-height: 600px;
        }

        /* Sidebar */
        .sidebar {
            border-right: 1px solid var(--glass-border);
            padding: 30px 25px;
            background: rgba(0, 0, 0, 0.08);
            display: flex;
            flex-direction: column;
            gap: 25px;
        }

        .sidebar-section h3 {
            font-family: var(--font-display);
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: var(--text-secondary);
            margin-bottom: 15px;
            font-weight: 700;
        }

        .btn-add-folder {
            width: 100%;
            padding: 12px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px dashed var(--glass-border);
            border-radius: 12px;
            color: var(--text-primary);
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: all 0.3s ease;
        }

        .btn-add-folder:hover {
            background: #ffffff1f;
            border-color: #00aeff;
            color: #00aeff;
        }

        /* Lista de Pastas */
        .folder-list {
            display: flex;
            flex-direction: column;
            gap: 8px;
            max-height: 400px;
            overflow-y: auto;
            padding-right: 5px;
        }

        /* Custom Scrollbar */
        ::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        ::-webkit-scrollbar-track {
            background: transparent;
        }
        ::-webkit-scrollbar-thumb {
            background: rgba(255, 255, 255, 0.1);
            border-radius: 10px;
        }
        ::-webkit-scrollbar-thumb:hover {
            background: rgba(255, 255, 255, 0.2);
        }

        .folder-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 16px;
            background: rgb(255 255 255 / 6%);
            border: 1px solid transparent;
            border-radius: 12px;
            cursor: pointer;
            transition: all 0.25s ease;
        }

        .folder-item:hover {
            background: rgba(255, 255, 255, 0.05);
            border-color: var(--glass-border-hover);
        }

        .folder-item.active {
            background: linear-gradient(135deg, rgba(23, 71, 134, 0.12), rgba(0, 139, 204, 0.12));
            border-color: rgba(23, 71, 134, 0.3);
            box-shadow: 0 4px 15px rgba(23, 71, 134, 0.05);
        }

        .folder-info {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .folder-icon {
            font-size: 1.3rem;
            color: #f59e0b; /* Amarelo pasta */
        }

        .folder-name {
            font-size: 0.9rem;
            font-weight: 600;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .folder-count {
            font-size: 0.75rem;
            color: var(--text-secondary);
            background: rgba(255, 255, 255, 0.05);
            padding: 2px 8px;
            border-radius: 100px;
            flex-shrink: 0;
        }

        /* Painel Central */
        .workspace {
            padding: 40px;
            display: flex;
            flex-direction: column;
            gap: 30px;
            overflow-y: auto;
            position: relative;
        }

        /* Estado Vazio */
        .empty-state {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            flex-grow: 1;
            text-align: center;
            color: var(--text-secondary);
            gap: 20px;
            animation: fadeIn 0.5s ease;
        }

        .empty-state-icon {
            font-size: 4.5rem;
            animation: float 4s ease-in-out infinite;
        }

        .empty-state h3 {
            font-family: var(--font-display);
            font-size: 1.5rem;
            color: var(--text-primary);
            font-weight: 700;
        }

        .empty-state p {
            max-width: 360px;
            font-size: 0.9rem;
            line-height: 1.5;
        }

        /* Workspace Cabeçalho */
        .workspace-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            animation: slideDown 0.4s ease;
        }

        .workspace-title h2 {
            font-family: var(--font-display);
            font-size: 1.6rem;
            font-weight: 800;
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .workspace-title span {
            font-size: 0.8rem;
            color: var(--text-secondary);
            font-weight: 400;
        }

        .btn-delete-folder {
            background: rgba(239, 68, 68, 0.08);
            border: 1px solid rgba(239, 68, 68, 0.15);
            color: var(--danger);
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .btn-delete-folder:hover {
            background: var(--danger);
            color: #fff;
            box-shadow: 0 4px 15px rgba(239, 68, 68, 0.3);
        }

        /* Upload Zone (Drag and Drop) */
        .upload-zone {
            background: rgba(255, 255, 255, 0.02);
            border: 2px dashed var(--glass-border);
            border-radius: 20px;
            padding: 40px 30px;
            text-align: center;
            cursor: pointer;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 15px;
            position: relative;
            overflow: hidden;
            animation: fadeIn 0.5s ease;
        }

        .upload-zone:hover, .upload-zone.dragover {
            border-color: var(--accent-primary);
            background: rgba(0, 139, 204, 0.04);
            box-shadow: inset 0 0 20px rgba(0, 139, 204, 0.05);
        }

        .upload-icon {
            font-size: 3rem;
            transition: transform 0.3s ease;
        }

        .upload-zone:hover .upload-icon {
            transform: translateY(-5px);
        }

        .upload-zone h4 {
            font-size: 1.05rem;
            font-weight: 700;
        }

        .upload-zone p {
            font-size: 0.8rem;
            color: var(--text-secondary);
        }

        .file-input {
            display: none;
        }

        /* Progresso de Upload */
        .upload-progress-container {
            width: 100%;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--glass-border);
            border-radius: 16px;
            padding: 20px;
            display: none;
            flex-direction: column;
            gap: 10px;
            animation: fadeIn 0.3s ease;
        }

        .progress-meta {
            display: flex;
            justify-content: space-between;
            font-size: 0.85rem;
            font-weight: 600;
        }

        .progress-bar-bg {
            height: 8px;
            background: rgba(255, 255, 255, 0.05);
            border-radius: 100px;
            overflow: hidden;
        }

        .progress-bar-fill {
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, var(--accent-primary), var(--accent-secondary));
            border-radius: 100px;
            transition: width 0.1s linear;
        }

        /* Lista de APKs (Cards) */
        .apks-section-title {
            font-family: var(--font-display);
            font-size: 1rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: var(--text-secondary);
            margin-top: 10px;
            font-weight: 700;
        }

        .apk-list {
            display: flex;
            flex-direction: column;
            gap: 12px;
            animation: fadeIn 0.6s ease;
        }

        .apk-card {
            background: rgba(255, 255, 255, 0.02);
            border: 1px solid var(--glass-border);
            border-radius: 16px;
            padding: 16px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            transition: all 0.25s ease;
        }

        .apk-card:hover {
            background: rgba(255, 255, 255, 0.04);
            border-color: var(--glass-border-hover);
            transform: translateX(4px);
        }

        .apk-card-info {
            display: flex;
            align-items: center;
            gap: 18px;
            min-width: 0;
        }

        .apk-badge {
            width: 44px;
            height: 44px;
            background: linear-gradient(135deg, rgba(23, 71, 134, 0.15), rgba(0, 139, 204, 0.15));
            border: 1px solid rgba(23, 71, 134, 0.2);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.3rem;
            color: #10b981;
            flex-shrink: 0;
        }

        .apk-meta {
            min-width: 0;
        }

        .apk-name {
            font-size: 0.95rem;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-bottom: 4px;
        }

        .apk-sub {
            font-size: 0.8rem;
            color: var(--text-secondary);
            display: flex;
            gap: 12px;
        }

        .apk-sub span {
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .btn-delete-apk {
         width: 13%;
         height: auto;
         border-radius: 10px;
         background: rgba(239, 68, 68, 0.08);
         border: 1px solid rgba(239, 68, 68, 0.12);
         color: var(--danger);
         display: flex;
         align-items: center;
         justify-content: center;
         cursor: pointer;
         transition: all 0.25s ease;
         flex-shrink: 0;
         padding: 7px;
        }

        .btn-delete-apk:hover {
            background: var(--danger);
            color: #fff;
            box-shadow: 0 0 10px rgba(239, 68, 68, 0.4);
        }

        /* ----------------------------------------------------
         * COMPONENTES GENÉRICOS (MODAL & TOAST)
         * ---------------------------------------------------- */
        
        /* Modal */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgb(5 5 10 / 14%);
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            z-index: 100;
            display: none;
            justify-content: center;
            align-items: center;
            animation: fadeIn 0.3s ease;
        }

        .modal-card {
            background: #2E2F35;
            border: 1px solid var(--glass-border);
            border-radius: 20px;
            padding: 30px;
            width: 90%;
            max-width: 440px;
            box-shadow: 0 20px 40px rgba(0,0,0,0.5);
            animation: scaleUp 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
        }

        .modal-card h3 {
            font-family: var(--font-display);
            font-size: 1.3rem;
            font-weight: 700;
            margin-bottom: 12px;
        }

        .modal-card p {
            color: var(--text-secondary);
            font-size: 0.85rem;
            margin-bottom: 24px;
            line-height: 1.5;
        }

        .modal-actions {
            display: flex;
            gap: 12px;
            margin-top: 10px;
        }

        .btn-secondary {
            flex: 1;
            padding: 12px;
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid var(--glass-border);
            border-radius: 10px;
            color: var(--text-primary);
            font-weight: 600;
            cursor: pointer;
            transition: all 0.25s ease;
        }

        .btn-secondary:hover {
            background: rgba(255, 255, 255, 0.08);
        }

        .btn-danger {
            flex: 1;
            padding: 12px;
            background: var(--danger);
            border: none;
            border-radius: 10px;
            color: #fff;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.25s ease;
        }

        .btn-danger:hover {
            filter: brightness(1.1);
            box-shadow: 0 4px 15px rgba(239, 68, 68, 0.4);
        }

        /* Toast Notifications */
        .toast-container {
            position: fixed;
            bottom: 30px;
            right: 30px;
            display: flex;
            flex-direction: column;
            gap: 10px;
            z-index: 1000;
        }

        .toast {
            background: rgba(18, 18, 30, 0.85);
            border-left: 4px solid var(--accent-primary);
            border-top: 1px solid var(--glass-border);
            border-bottom: 1px solid var(--glass-border);
            border-right: 1px solid var(--glass-border);
            backdrop-filter: blur(15px);
            -webkit-backdrop-filter: blur(15px);
            padding: 15px 22px;
            border-radius: 12px;
            color: #fff;
            font-size: 0.9rem;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 12px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.3);
            animation: slideInRight 0.3s cubic-bezier(0.16, 1, 0.3, 1);
            min-width: 280px;
            max-width: 400px;
        }

        .toast.success {
            border-left-color: var(--success);
        }

        .toast.error {
            border-left-color: var(--danger);
        }

        /* ----------------------------------------------------
         * ANIMAÇÕES CSS
         * ---------------------------------------------------- */
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        @keyframes scaleUp {
            from { transform: scale(0.95); opacity: 0; }
            to { transform: scale(1); opacity: 1; }
        }

        @keyframes slideDown {
            from { transform: translateY(-15px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }

        @keyframes slideInRight {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }

        @keyframes float {
            0%, 100% { transform: translateY(0px); }
            50% { transform: translateY(-10px); }
        }

        /* ----------------------------------------------------
         * RESPONSIVIDADE
         * ---------------------------------------------------- */
        @media (max-width: 900px) {
            .main-layout {
                grid-template-columns: 1fr;
            }
            .sidebar {
                border-right: none;
                border-bottom: 1px solid var(--glass-border);
                padding: 20px;
            }
            .workspace {
                padding: 25px;
            }
        }
    </style>
</head>
<body>

    <!-- Globos Luminosos de Fundo -->
    <div class="orb orb-1"></div>
    <div class="orb orb-2"></div>

    <!-- Container do Toast -->
    <div class="toast-container" id="toastContainer"></div>

    <?php if (!$autenticado): ?>
    
    <!-- 1. TELA DE LOGIN GLASSMORPHIC -->
    <div class="login-card" id="loginCard">
        <!-- <span class="login-logo">🤖</span> -->
         <img src="./fm.png" alt="Logo" class="logo-icon">
        <h2>Acesso ao Painel</h2>
        <p>Insira a senha para continuar</p>
        
        <form id="loginForm">
            <div class="input-group">
                <label for="senha">Senha Mestra</label>
                <input type="password" id="senha" name="senha" class="input-field" placeholder="••••••••" required autofocus autocomplete="current-password">
            </div>
            
            <button type="submit" class="btn" style="margin-top: 10px;">Entrar no Painel</button>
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
            toast.innerHTML = `
                <span>${tipo === 'success' ? '✅' : '❌'}</span>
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
        
        <!-- Header -->
        <header>
            <div class="logo-area">
                <img src="./fmLogo.png" alt="Logo" class="logo-icon">
                <div class="logo-text">
                                      
                    <span style="font-weight: bold;">Buddy APK Transfer</span>
                </div>
            </div>
            
            <div class="header-actions">
                <div class="stats-badge">
                    📁 Pastas: <strong id="statPastas">0</strong>
                </div>
                <div class="stats-badge">
                    📦 APKs Totais: <strong id="statApks">0</strong>
                </div>
                <a href="painel.php?logout=1" class="btn-logout">Sair do Painel</a>
            </div>
        </header>

        <!-- Layout Interno -->
        <div class="main-layout">
            
            <!-- Sidebar -->
            <div class="sidebar">
                <div class="sidebar-section">
                    <h3>Ações</h3>
                    <button class="btn-add-folder" onclick="abrirModalPasta()">
                        <span>➕</span> Criar Novo Evento
                    </button>
                </div>

                <div class="sidebar-section" style="flex-grow: 1; display: flex; flex-direction: column;">
                    <h3>Pastas (Eventos)</h3>
                    <div class="folder-list" id="folderList">
                        <!-- Gerado por JS -->
                    </div>
                </div>
            </div>

            <!-- Área de Trabalho (Workspace) -->
            <div class="workspace" id="workspace">
                
                <!-- Estado Inicial Vazio -->
                <div class="empty-state" id="emptyState">
                    <span class="empty-state-icon">📁</span>
                    <h3>Nenhuma Pasta Selecionada</h3>
                    <p>Selecione uma pasta de evento no menu lateral ou crie uma nova para fazer uploads e gerenciar os arquivos.</p>
                </div>

                <!-- Conteúdo Dinâmico do Evento Selecionado -->
                <div id="activeWorkspace" style="display: none; flex-direction: column; gap: 30px; height: 100%;">
                    
                    <!-- Topo do Workspace -->
                    <div class="workspace-header">
                        <div class="workspace-title">
                            <h2 id="activeFolderName">Nome do Evento</h2>
                            <span id="activeFolderKey">Chave física da pasta</span>
                        </div>
                        <button class="btn-delete-folder" onclick="confirmarExcluirPasta()">Excluir Pasta</button>
                    </div>

                    <!-- Dropzone / Upload Area -->
                    <div class="upload-zone" id="dropzone" onclick="document.getElementById('fileInput').click()">
                        <span class="upload-icon">🚀</span>
                        <h4>Arraste o arquivo APK aqui ou clique para selecionar</h4>
                        <p>Apenas arquivos com extensão .APK são permitidos</p>
                        <input type="file" id="fileInput" class="file-input" accept=".apk">
                    </div>

                    <!-- Barra de progresso do upload -->
                    <div class="upload-progress-container" id="progressContainer">
                        <div class="progress-meta">
                            <span id="progressFileName">uploading_file.apk</span>
                            <span id="progressPercentage">0%</span>
                        </div>
                        <div class="progress-bar-bg">
                            <div class="progress-bar-fill" id="progressBarFill"></div>
                        </div>
                    </div>

                    <!-- Lista de APKs existentes na pasta -->
                    <div style="display: flex; flex-direction: column; gap: 15px; flex-grow: 1;">
                        <h3 class="apks-section-title">APKs Disponíveis neste Evento</h3>
                        <div class="apk-list" id="apkList">
                            <!-- Gerado dinamicamente -->
                        </div>
                    </div>

                </div>

            </div>

        </div>

    </div>

    <!-- 3. MODAIS & OVERLAYS -->
    
    <!-- Modal: Nova Pasta -->
    <div class="modal-overlay" id="modalPasta">
        <div class="modal-card">
            <h3>Criar Novo Evento</h3>
            <p>Digite o nome do evento. O sistema criará automaticamente uma pasta otimizada para armazenar os arquivos APK correspondentes.</p>
            
            <div class="input-group" style="margin-bottom: 25px;">
                <label for="nomePastaInput">Nome do Evento</label>
                <input type="text" id="nomePastaInput" class="input-field" placeholder="Ex: Evento Corporativo Nestlé" required>
            </div>

            <div class="modal-actions">
                <button class="btn-secondary" onclick="fecharModalPasta()">Cancelar</button>
                <button class="btn" style="flex: 1; padding: 12px;" onclick="salvarNovaPasta()">Criar Evento</button>
            </div>
        </div>
    </div>

    <!-- Modal: Confirmação Exclusão Pasta -->
    <div class="modal-overlay" id="modalExcluirPasta">
        <div class="modal-card">
            <h3 style="color: var(--danger);">Excluir esta Pasta?</h3>
            <p>Atenção! Esta ação é irreversível. A pasta física e <strong>TODOS</strong> os arquivos APK contidos nela serão excluídos permanentemente do servidor.</p>
            
            <div class="modal-actions">
                <button class="btn-secondary" onclick="fecharModalExcluirPasta()">Cancelar</button>
                <button class="btn-danger" onclick="excluirPastaAtiva()">Sim, Excluir Tudo</button>
            </div>
        </div>
    </div>

    <!-- Modal: Confirmação Exclusão APK -->
    <div class="modal-overlay" id="modalExcluirApk">
        <div class="modal-card">
            <h3 style="color: var(--danger);">Excluir APK?</h3>
            <p>Você tem certeza de que deseja excluir permanentemente o arquivo <strong id="deleteApkNameText">nome.apk</strong> deste evento?</p>
            
            <div class="modal-actions">
                <button class="btn-secondary" onclick="fecharModalExcluirApk()">Cancelar</button>
                <button class="btn-danger" id="confirmDeleteApkBtn">Excluir APK</button>
            </div>
        </div>
    </div>

    <!-- JS do Painel -->
    <script>
        let pastaSelecionada = null; // Guarda o ID da pasta ativa
        let dadosCarregados = null;  // Guarda os dados brutos recebidos da API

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
        });

        // Chamar a API e renderizar dados
        async function carregarDados() {
            try {
                const res = await fetch('painel.php?api=listar');
                const data = await res.json();
                
                if (data.status === 'sucesso') {
                    dadosCarregados = data.eventos;
                    
                    // Atualizar estatísticas superiores
                    document.getElementById('statPastas').innerText = data.total_pastas;
                    document.getElementById('statApks').innerText = data.total_apks;
                    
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

            if (dadosCarregados.length === 0) {
                list.innerHTML = `
                    <div style="text-align: center; color: var(--text-secondary); font-size: 0.85rem; padding: 20px 0;">
                        Nenhuma pasta ativa.
                    </div>
                `;
                return;
            }

            dadosCarregados.forEach(folder => {
                const item = document.createElement('div');
                item.className = `folder-item ${pastaSelecionada === folder.id ? 'active' : ''}`;
                item.onclick = () => selecionarPasta(folder.id);
                
                item.innerHTML = `
                    <div class="folder-info">
                        <span class="folder-icon">📁</span>
                        <span class="folder-name" title="${folder.nome_evento}">${folder.nome_evento}</span>
                    </div>
                    <span class="folder-count">${folder.quantidade}</span>
                `;
                list.appendChild(item);
            });
        }

        // Selecionar uma pasta para gerenciar no Workspace
        function selecionarPasta(id) {
            pastaSelecionada = id;
            
            // Marcar ativo no HTML lateral
            const items = document.querySelectorAll('.folder-item');
            items.forEach(el => el.classList.remove('active'));
            
            // Achar correspondente
            const pastaObj = dadosCarregados.find(f => f.id === id);
            if (!pastaObj) return;

            // Ativa o estilo selecionado na barra lateral
            renderizarPastas();

            // Alternar visibilidade
            document.getElementById('emptyState').style.display = 'none';
            document.getElementById('activeWorkspace').style.display = 'flex';

            // Preencher dados
            document.getElementById('activeFolderName').innerText = pastaObj.nome_evento;
            document.getElementById('activeFolderKey').innerText = `Diretório físico: /${pastaObj.id}`;

            // Renderizar APKs internos
            renderizarApks(pastaObj.apks);
        }

        // Renderizar a lista de arquivos APK na pasta selecionada
        function renderizarApks(apks) {
            const list = document.getElementById('apkList');
            list.innerHTML = '';

            if (apks.length === 0) {
                list.innerHTML = `
                    <div style="text-align: center; color: var(--text-secondary); padding: 40px 0; font-size: 0.9rem; background: rgba(255,255,255,0.01); border-radius: 16px; border: 1px dashed rgba(255,255,255,0.05)">
                        Nenhum arquivo APK nesta pasta. Comece fazendo um upload acima!
                    </div>
                `;
                return;
            }

            apks.forEach(file => {
                const card = document.createElement('div');
                card.className = 'apk-card';
                
                card.innerHTML = `
                    <div class="apk-card-info">
                        <div class="apk-badge">🤖</div>
                        <div class="apk-meta">
                            <div class="apk-name" title="${file.nome}">${file.nome}</div>
                            <div class="apk-sub">
                                <span>⚖️ <strong>${file.tamanho}</strong></span>
                                <span>📅 ${file.data}</span>
                            </div>
                        </div>
                    </div>
                    <button class="btn-delete-apk" onclick="confirmarExcluirApk(decodeURIComponent('${encodeURIComponent(file.nome)}'))" title="Excluir APK">Excluir APK</button>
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

            progressFileName.innerText = file.name;
            progressPercentage.innerText = '0%';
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
                    progressPercentage.innerText = `${percent}%`;
                    progressBarFill.style.width = `${percent}%`;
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
        // EXCLUSÃO DE ARQUIVO APK
        // ----------------------------------------------------
        let apkParaDeletar = null;

        function confirmarExcluirApk(nomeApk) {
            apkParaDeletar = nomeApk;
            document.getElementById('deleteApkNameText').innerText = nomeApk;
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
                const data = await res.json();

                if (data.status === 'sucesso') {
                    showToast(data.mensagem, 'success');
                    carregarDados();
                } else {
                    showToast(data.mensagem, 'error');
                }
            } catch (e) {
                showToast('Erro ao tentar excluir o APK.', 'error');
            }
        }

        // ----------------------------------------------------
        // CRIAÇÃO E EXCLUSÃO DE PASTAS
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

        function confirmarExcluirPasta() {
            if (!pastaSelecionada) return;
            document.getElementById('modalExcluirPasta').style.display = 'flex';
        }

        function fecharModalExcluirPasta() {
            document.getElementById('modalExcluirPasta').style.display = 'none';
        }

        async function excluirPastaAtiva() {
            if (!pastaSelecionada) return;

            fecharModalExcluirPasta();

            try {
                const formData = new FormData();
                formData.append('action', 'deletar_pasta');
                formData.append('pasta', pastaSelecionada);

                const res = await fetch('painel.php', {
                    method: 'POST',
                    body: formData
                });
                const data = await res.json();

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
                showToast('Erro ao excluir a pasta.', 'error');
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
            
            let emoji = '✅';
            if (tipo === 'error') emoji = '❌';

            toast.innerHTML = `
                <span>${emoji}</span>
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
