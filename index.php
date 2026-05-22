<?php
/**
 * API Buddy APK Transfer - Versão Avançada
 * Lista pastas e TODOS os arquivos APK dentro delas.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');

$protocolo = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http");
$base_url = $protocolo . "://" . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'];
$base_url = str_replace('index.php', '', $base_url);

$eventos = [];
$pastas = glob('*', GLOB_ONLYDIR);

if ($pastas) {
    foreach ($pastas as $pasta) {
        // Busca todos os APKs na pasta
        $arquivos = glob($pasta . '/*.{apk,APK}', GLOB_BRACE);
        
        if (!empty($arquivos)) {
            // Ordena por data (mais recente primeiro)
            usort($arquivos, function($a, $b) {
                return filemtime($b) - filemtime($a);
            });

            $lista_apks = [];
            foreach ($arquivos as $arq) {
                $nome = basename($arq);
                $lista_apks[] = [
                    "nome" => $nome,
                    "url" => $base_url . rawurlencode($pasta) . "/" . rawurlencode($nome),
                    "data" => date("d/m/Y H:i", filemtime($arq)),
                    "tamanho" => round(filesize($arq) / (1024 * 1024), 2) . " MB"
                ];
            }
            
            $eventos[] = [
                "id" => $pasta,
                "nome_evento" => ucwords(str_replace(['_', '-'], ' ', $pasta)),
                "quantidade" => count($lista_apks),
                "apks" => $lista_apks
            ];
        }
    }
}

echo json_encode($eventos, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
