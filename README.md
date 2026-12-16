# Buddy APK Transfer (`instaladorAPK-Buddy`)

Solução **React Native (Android / Kotlin)** + **PHP** para distribuição privada, download e instalação direta de arquivos `.apk` em robôs **Buddy** e dispositivos Android de campo — funcionando como uma loja interna organizada por eventos, sem depender da Google Play Store.

> **Problema e resultado:** antes, atualizar aplicativos nos robôs exigia conexão física via cabo USB/ADB ou cópia manual de arquivos em cada aparelho. Com o **Buddy APK Transfer**, basta subir o `.apk` na pasta do evento pelo painel web para que qualquer robô baixe e instale a versão nova diretamente pela tela, em poucos toques.

---

## Arquitetura Geral

O projeto combina um aplicativo mobile em **React Native + módulo nativo Kotlin** com um servidor leve em **PHP**:

1. **Aplicativo Mobile (`App.tsx` — React Native 0.85 + TypeScript)**
   - Interface otimizada para tela horizontal de robô/tablet (barra lateral fixa + grade de eventos em 3 colunas), ícones vetoriais (`react-native-svg`) e tipografia customizada (`Outfit` e `DM Sans`).
   - Sincronização com a API REST JSON (`index.php`), exibindo pastas de eventos, quantidade de pacotes, tamanho em MB e data/hora no fuso de Brasília (`America/Sao_Paulo`).
   - Download com progresso em tempo real e cancelamento via `@dr.pogodin/react-native-fs`, limpando automaticamente arquivos incompletos em caso de erro ou interrupção.
   - Monitoramento do aplicativo de captura (`com.bynexti.camerashot`) com atualização automática ao retornar do instalador (`AppState`), atalho para abrir o app e atalho para desinstalação.
   - Controle de armazenamento local com total de arquivos/MB baixados e limpeza rápida da pasta de downloads sem afetar aplicativos já instalados.
2. **Módulo Nativo Android (`android/app/src/main/java/com/buddyapktransfer/`)**
   - `ApkInstallerModule.kt`, `ApkInstallerPackage.kt` e `ApkFileProvider.kt` (exposto como `NativeModules.ApkInstaller`):
     - `canRequestPackageInstalls()` e `openUnknownSourcesSettings()`: verifica e solicita a permissão de instalação de fontes desconhecidas (Android 8+).
     - `getApkInfo(path)`: lê o `packageName` diretamente do arquivo `.apk` via `PackageManager.getPackageArchiveInfo`, informando se já está instalado e se possui `LaunchIntent`.
     - `installApk(path)`: gera uma `content://` URI segura via `FileProvider` (`${applicationId}.apkprovider`, configurado em `res/xml/apk_file_paths.xml`) e dispara o instalador de pacotes do sistema com `FLAG_GRANT_READ_URI_PERMISSION`.
     - `openApp(packageName)`: inicia diretamente qualquer aplicativo instalado pelo pacote.
3. **Backend & Painel Administrativo Web (`index.php` e `painel.php`)**
   - **`index.php`**: API JSON que varre os diretórios de eventos, ordena os `.apk` do mais recente para o mais antigo e retorna nome, URL codificada, data e tamanho em MB.
   - **`painel.php`**: painel administrativo web com autenticação por sessão e endpoints AJAX para:
     - Criar, renomear e excluir pastas de eventos;
     - Fazer upload de `.apk` (com suporte a *drag-and-drop*), renomear e excluir arquivos;
     - Proteção contra *directory traversal*, links simbólicos e validação estrita de nomes/extensões.

---

## Estrutura do Projeto

```text
.
├── App.tsx                                                    # Interface principal, sincronização, downloads e estado local
├── index.js                                                   # Ponto de entrada do React Native
├── react-native-intent-launcher.d.ts                          # Tipagens TypeScript para react-native-intent-launcher
├── android/
│   └── app/src/main/
│       ├── AndroidManifest.xml                                # Permissões (instalação, pacotes) e declaração do ApkFileProvider
│       ├── assets/fonts/                                      # Fontes Outfit e DM Sans
│       ├── res/xml/apk_file_paths.xml                         # Caminhos autorizados para o FileProvider
│       └── java/com/buddyapktransfer/
│           ├── MainApplication.kt                             # Registro do ApkInstallerPackage
│           ├── ApkInstallerPackage.kt                         # Package React Native do módulo nativo
│           ├── ApkInstallerModule.kt                          # Ponte nativa para instalação, leitura de APK e abertura de apps
│           └── ApkFileProvider.kt                             # FileProvider dedicado para entrega segura de APKs
├── index.php                                                  # API JSON de listagem de eventos e APKs
├── painel.php                                                 # Painel web administrativo (upload e gestão de eventos/APKs)
└── package.json                                               # Dependências e scripts npm
```

---

## Stack & Dependências Principais

- **Mobile:** React Native `0.85.3`, React `19.2.3`, TypeScript `5.8`, Node `>= 22.11`
- **Nativo Android:** Kotlin, `androidx.core.content.FileProvider`, `PackageManager`
- **Bibliotecas JS:** `@dr.pogodin/react-native-fs`, `react-native-svg`, `react-native-safe-area-context`, `react-native-intent-launcher`, `react-native-file-viewer`
- **Backend Web:** PHP 7.4+ / 8.x (AJAX + sessão)

---

## Como Executar

### 1. Instalar dependências
```bash
npm install
```

### 2. Iniciar o Metro e rodar no Android
```bash
npm start
# Em outro terminal:
npm run android
```

### 3. Gerar APK de release (Android)
```bash
cd android
./gradlew assembleRelease
```

### 4. Lint
```bash
npm run lint
```

---

## Configuração do Servidor PHP

1. Publique `index.php` e `painel.php` na pasta raiz de distribuição do seu servidor PHP (com permissão de escrita para criar subpastas de eventos e receber uploads).
2. Defina a senha do painel na variável de ambiente `PAINEL_SENHA` (obrigatória; sem ela, o painel não abre).
3. Ajuste a URL do endpoint de listagem em `App.tsx` (`buscarEventos`) caso hospede em outro domínio.
4. No servidor PHP, ajuste `upload_max_filesize` e `post_max_size` conforme o tamanho dos seus arquivos `.apk` (ex.: `150M` ou superior).
