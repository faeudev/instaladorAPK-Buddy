import React, { useEffect, useState, useCallback, useRef } from 'react';
import {
  View,
  Text,
  FlatList,
  TouchableOpacity,
  StyleSheet,
  Alert,
  ActivityIndicator,
  StatusBar,
  Platform,
  Linking,
  Image,
  PermissionsAndroid,
  NativeModules,
  AppState,
  StyleProp,
  ViewStyle,
  useWindowDimensions,
} from 'react-native';
import {
  SafeAreaProvider,
  useSafeAreaInsets,
} from 'react-native-safe-area-context';
import * as RNFS from '@dr.pogodin/react-native-fs';
import FileViewer from 'react-native-file-viewer';
import IntentLauncher from 'react-native-intent-launcher';
import Svg, { Path, Circle, Rect } from 'react-native-svg';

const FM_LOGO = require('./fmLogo.png');

const CAMERASHOT_PACKAGE = 'com.bynexti.camerashot';

interface ApkInstallerNativeModule {
  canRequestPackageInstalls(): Promise<boolean>;
  openUnknownSourcesSettings(): Promise<string>;
  installApk(path: string): Promise<boolean>;
  getApkInfo(path: string): Promise<ApkInfoNativa | null>;
  openApp(packageName: string): Promise<boolean>;
}

interface ApkInfoNativa {
  packageName: string;
  installed: boolean;
  launchable: boolean;
}

const ApkInstaller = NativeModules.ApkInstaller as
  | ApkInstallerNativeModule
  | undefined;

/**
 * Interfaces para a API
 */
interface InfoAPK {
  nome: string;
  url: string;
  data: string;
  tamanho: string;
}

interface Evento {
  id: string;
  nome_evento: string;
  quantidade: number;
  apks: InfoAPK[];
}

interface DownloadAtivo {
  nome: string;
  jobId: number;
  bytesWritten: number;
  contentLength: number;
}

const DOWNLOAD_FOLDER =
  Platform.OS === 'android' && RNFS.DownloadDirectoryPath
    ? `${RNFS.DownloadDirectoryPath}/APKs FM`
    : `${RNFS.DocumentDirectoryPath}/APKs FM`;

/**
 * Paleta Futuremedia (Proposta A)
 */
const C = {
  fundo: '#001A33',
  lateral: '#00142A',
  card: '#0A2540',
  borda: 'rgba(255,255,255,0.08)',
  bordaForte: 'rgba(255,255,255,0.14)',
  texto: '#F1F5F9',
  textoSuave: '#E2E8F0',
  textoMudo: '#94A3B8',
  textoClaro: '#CBD5E1',
  azul: '#0077B3',
  azulClaro: '#7CC8EE',
  azulTint: 'rgba(0,139,204,0.16)',
  verde: '#4ADE80',
  amarelo: '#FDE047',
  vermelho: '#FCA5A5',
};

const F = {
  titulo: 'Outfit-SemiBold',
  regular: 'DMSans-Regular',
  semibold: 'DMSans-SemiBold',
  bold: 'DMSans-Bold',
};

const formatarMB = (bytes: number) =>
  `${(bytes / 1048576).toFixed(1).replace('.', ',')} MB`;

const formatarTamanho = (tamanho: string) => tamanho.replace('.', ',');

// O sistema do robô vem com fuso da China; fixa o horário de Brasília
const formatarHora = (data: Date) =>
  data.toLocaleTimeString('pt-BR', {
    timeZone: 'America/Sao_Paulo',
    hour: '2-digit',
    minute: '2-digit',
  });

/**
 * Ícones (traço, 24x24)
 */
type IconeProps = { cor: string; tamanho?: number };

const IconeCamera = ({ cor, tamanho = 22 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M4 8h3l2-3h6l2 3h3v11H4z" />
    <Circle cx={12} cy={13} r={3.5} />
  </Svg>
);

const IconeSincronizar = ({ cor, tamanho = 18 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M20 11a8 8 0 0 0-14.9-3.9L4 8.5" />
    <Path d="M4 4v4.5h4.5" />
    <Path d="M4 13a8 8 0 0 0 14.9 3.9l1.1-1.4" />
    <Path d="M20 20v-4.5h-4.5" />
  </Svg>
);

const IconeLixeira = ({ cor, tamanho = 17 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M4 7h16" />
    <Path d="M9 7V4h6v3" />
    <Path d="M6 7l1 13h10l1-13" />
  </Svg>
);

const IconePasta = ({ cor, tamanho = 24 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z" />
  </Svg>
);

const IconeSeta = ({ cor, tamanho = 22, voltar = false }: IconeProps & { voltar?: boolean }) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
    <Path d={voltar ? 'M15 6l-6 6 6 6' : 'M9 6l6 6-6 6'} />
  </Svg>
);

const IconeCelular = ({ cor, tamanho = 26 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
    <Rect x={6} y={2.5} width={12} height={19} rx={2.5} />
    <Path d="M10.5 18.5h3" />
  </Svg>
);

const IconeDownload = ({ cor, tamanho = 26 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M12 4v11" />
    <Path d="M7 10l5 5 5-5" />
    <Path d="M5 20h14" />
  </Svg>
);

const IconePacote = ({ cor, tamanho = 26 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M4 7l8-4 8 4v10l-8 4-8-4z" />
    <Path d="M4 7l8 4 8-4" />
    <Path d="M12 11v10" />
  </Svg>
);

const IconeNuvem = ({ cor, tamanho = 26 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M7 18a4.5 4.5 0 0 1-.5-9 6 6 0 0 1 11.5 1.5A3.75 3.75 0 0 1 17.5 18" />
    <Path d="M12 12v8" />
    <Path d="M9 17l3 3 3-3" />
  </Svg>
);

const IconePlay = ({ cor, tamanho = 16 }: IconeProps) => (
  <Svg width={tamanho} height={tamanho} viewBox="0 0 24 24" fill="none" stroke={cor} strokeWidth={2.2} strokeLinecap="round" strokeLinejoin="round">
    <Path d="M7 4l12 8-12 8z" />
  </Svg>
);

/**
 * Botão padrão: primário (azul), secundário (contorno), destaque (azul suave)
 * ou perigo (contorno vermelho)
 */
type Variante = 'primario' | 'secundario' | 'destaque' | 'perigo' | 'vermelho';

function Botao({
  titulo,
  onPress,
  variante = 'primario',
  icone,
  disabled,
  style,
}: {
  titulo: string;
  onPress: () => void;
  variante?: Variante;
  icone?: React.ReactNode;
  disabled?: boolean;
  style?: StyleProp<ViewStyle>;
}) {
  return (
    <TouchableOpacity
      onPress={onPress}
      disabled={disabled}
      activeOpacity={0.75}
      style={[
        styles.botao,
        styles[`botao_${variante}`],
        disabled && styles.botaoDesativado,
        style,
      ]}
    >
      {icone}
      <Text style={[styles.botaoTexto, styles[`botaoTexto_${variante}`]]}>
        {titulo}
      </Text>
    </TouchableOpacity>
  );
}

function Etiqueta({ texto, cor, fundo }: { texto: string; cor: string; fundo: string }) {
  return (
    <View style={[styles.etiqueta, { backgroundColor: fundo }]}>
      <Text style={[styles.etiquetaTexto, { color: cor }]}>{texto}</Text>
    </View>
  );
}

function MainApp() {
  const [eventos, setEventos] = useState<Evento[]>([]);
  const [loading, setLoading] = useState(true);
  const [pastaSelecionada, setPastaSelecionada] = useState<Evento | null>(null);
  const [download, setDownload] = useState<DownloadAtivo | null>(null);
  const [baixados, setBaixados] = useState<Record<string, boolean>>({});
  // Pacote Android de cada APK baixado (lido do próprio arquivo), por nome de arquivo
  const [appsInfo, setAppsInfo] = useState<Record<string, ApkInfoNativa>>({});
  const [espacoUsado, setEspacoUsado] = useState({ arquivos: 0, bytes: 0 });
  const [ultimaSincronizacao, setUltimaSincronizacao] = useState<Date | null>(null);
  const [isCameraShotInstalled, setIsCameraShotInstalled] = useState(false);
  const downloadCancelado = useRef(false);

  const isDownloading = download !== null;
  const insets = useSafeAreaInsets();
  const { width: larguraTela } = useWindowDimensions();
  // 288 da lateral, 44 de margem de cada lado e 2 espaços de 20 entre 3 colunas
  const larguraCardEvento = Math.floor((larguraTela - 288 - 88 - 40) / 3);

  const requestStoragePermission = async () => {
    if (Platform.OS !== 'android') return;
    try {
      await PermissionsAndroid.requestMultiple([
        PermissionsAndroid.PERMISSIONS.WRITE_EXTERNAL_STORAGE,
        PermissionsAndroid.PERMISSIONS.READ_EXTERNAL_STORAGE,
      ]);
    } catch (err) {
      console.warn(err);
    }
  };

  const verificarEstado = useCallback(async () => {
    // Verificar se o CameraShot está instalado
    if (Platform.OS === 'android') {
      try {
        const installed = await IntentLauncher.isAppInstalled(CAMERASHOT_PACKAGE);
        setIsCameraShotInstalled(!!installed);
      } catch {
        setIsCameraShotInstalled(false);
      }
    }

    // Verificar arquivos baixados
    try {
      const exists = await RNFS.exists(DOWNLOAD_FOLDER);
      if (!exists) {
        try {
          await RNFS.mkdir(DOWNLOAD_FOLDER);
        } catch (err) {
          console.error('Erro ao criar pasta:', err);
        }
        setBaixados({});
        setAppsInfo({});
        setEspacoUsado({ arquivos: 0, bytes: 0 });
        return;
      }

      const files = (await RNFS.readDir(DOWNLOAD_FOLDER)).filter(f => f.isFile());
      const baixadosMap: Record<string, boolean> = {};
      const infoMap: Record<string, ApkInfoNativa> = {};
      let totalBytes = 0;
      await Promise.all(
        files.map(async f => {
          baixadosMap[f.name] = true;
          totalBytes += Number(f.size) || 0;
          if (Platform.OS === 'android' && ApkInstaller?.getApkInfo) {
            try {
              const info = await ApkInstaller.getApkInfo(f.path);
              if (info) {
                infoMap[f.name] = info;
              }
            } catch (err) {
              console.warn('Erro ao ler APK:', f.name, err);
            }
          }
        }),
      );
      setBaixados(baixadosMap);
      setAppsInfo(infoMap);
      setEspacoUsado({ arquivos: files.length, bytes: totalBytes });
    } catch (err) {
      console.error('Erro ao verificar arquivos:', err);
    }
  }, []);

  const buscarEventos = useCallback(async () => {
    try {
      setLoading(true);
      const res = await fetch('https://roboparaeventos.com.br/dev/uploadBuddy/');
      const data = await res.json();
      setEventos(Array.isArray(data) ? data : []);
      setUltimaSincronizacao(new Date());
      await verificarEstado();
    } catch (err) {
      console.error('Erro ao buscar eventos:', err);
    } finally {
      setLoading(false);
    }
  }, [verificarEstado]);

  useEffect(() => {
    requestStoragePermission();
    buscarEventos();
  }, [buscarEventos]);

  // Ao voltar do instalador (ou de outro app), atualiza o status de instalação
  useEffect(() => {
    const sub = AppState.addEventListener('change', estado => {
      if (estado === 'active') {
        verificarEstado();
      }
    });
    return () => sub.remove();
  }, [verificarEstado]);

  const abrirApp = async (packageName: string) => {
    try {
      await ApkInstaller?.openApp(packageName);
    } catch (error) {
      const detalhe = error instanceof Error && error.message ? error.message : '';
      Alert.alert('Não foi possível abrir o aplicativo', detalhe);
    }
  };

  // Sincroniza a pasta selecionada com os dados recém-carregados da API
  useEffect(() => {
    if (pastaSelecionada) {
      const pastaAtualizada = eventos.find(e => e.id === pastaSelecionada.id);
      if (pastaAtualizada && pastaAtualizada !== pastaSelecionada) {
        setPastaSelecionada(pastaAtualizada);
      }
    }
  }, [eventos, pastaSelecionada]);

  const instalarApk = async (path: string) => {
    if (Platform.OS !== 'android') {
      await FileViewer.open(path);
      return;
    }

    try {
      if (!ApkInstaller) {
        throw new Error(
          'O instalador nativo não está disponível nesta versão do aplicativo.',
        );
      }

      const podeInstalar = await ApkInstaller.canRequestPackageInstalls();

      if (!podeInstalar) {
        Alert.alert(
          'Autorizar instalação de APK',
          'O software do robô bloqueou a instalação por esta fonte. Abra as configurações, ative "Permitir desta fonte", volte ao aplicativo e toque em INSTALAR novamente.',
          [
            { text: 'Cancelar', style: 'cancel' },
            {
              text: 'ABRIR CONFIGURAÇÕES',
              onPress: async () => {
                try {
                  await ApkInstaller.openUnknownSourcesSettings();
                } catch (error) {
                  console.error('Erro ao abrir permissão de instalação:', error);
                  Alert.alert(
                    'Erro',
                    'Não foi possível abrir automaticamente a configuração. Acesse Configurações > Aplicativos > Acesso especial > Instalar apps desconhecidos e autorize o Buddy APK Transfer.',
                  );
                }
              },
            },
          ],
        );
        return;
      }

      // O módulo nativo gera a content URI pelo FileProvider real e
      // concede ao instalador do sistema acesso temporário de leitura.
      await ApkInstaller.installApk(path);
    } catch (error) {
      console.error('Erro ao abrir instalador do APK:', error);
      const detalhe =
        error instanceof Error && error.message
          ? `\n\nDetalhe: ${error.message}`
          : '';
      Alert.alert(
        'Não foi possível abrir o instalador',
        `O APK foi baixado, mas o software do robô bloqueou a abertura do instalador.${detalhe}`,
      );
    }
  };

  const handleDownloadEInstalacaoDireta = async (url: string, nome: string) => {
    if (isDownloading) return;

    const downloadDest = `${DOWNLOAD_FOLDER}/${nome}`;

    try {
      // Garantir que a pasta existe antes de baixar
      if (!(await RNFS.exists(DOWNLOAD_FOLDER))) {
        await RNFS.mkdir(DOWNLOAD_FOLDER);
      }

      // Se já existe, apenas abre para instalar
      if (await RNFS.exists(downloadDest)) {
        await instalarApk(downloadDest);
        return;
      }

      downloadCancelado.current = false;
      const { jobId, promise } = RNFS.downloadFile({
        fromUrl: url,
        toFile: downloadDest,
        background: true,
        progressInterval: 250,
        progress: res => {
          setDownload(atual =>
            atual
              ? {
                  ...atual,
                  bytesWritten: res.bytesWritten,
                  contentLength: res.contentLength,
                }
              : atual,
          );
        },
      });
      setDownload({ nome, jobId, bytesWritten: 0, contentLength: 0 });

      const downloadResult = await promise;
      if (downloadResult.statusCode !== 200) {
        throw new Error(`Status ${downloadResult.statusCode}`);
      }

      setBaixados(prev => ({ ...prev, [nome]: true }));
      setDownload(null);
      await verificarEstado();
      await instalarApk(downloadDest);
    } catch (err) {
      setDownload(null);
      // Não deixa arquivo incompleto na pasta (senão ele aparece como "baixado")
      try {
        if (await RNFS.exists(downloadDest)) {
          await RNFS.unlink(downloadDest);
        }
      } catch {}
      await verificarEstado();
      if (!downloadCancelado.current) {
        console.error('Erro no download:', err);
        Alert.alert('Erro', 'Falha no download.');
      }
    }
  };

  const cancelarDownload = () => {
    if (!download) return;
    downloadCancelado.current = true;
    RNFS.stopDownload(download.jobId);
  };

  const limparPastaApks = async () => {
    Alert.alert(
      'Limpar downloads',
      'Deseja remover todos os APKs baixados da pasta "APKs FM"? Os aplicativos instalados não serão removidos.',
      [
        { text: 'Cancelar', style: 'cancel' },
        {
          text: 'LIMPAR TUDO',
          style: 'destructive',
          onPress: async () => {
            try {
              if (await RNFS.exists(DOWNLOAD_FOLDER)) {
                await RNFS.unlink(DOWNLOAD_FOLDER);
                await RNFS.mkdir(DOWNLOAD_FOLDER);
              }
              await verificarEstado();
              Alert.alert('Sucesso', 'Pasta de downloads limpa com sucesso!');
            } catch (err) {
              console.error('Erro ao limpar pasta:', err);
              Alert.alert('Erro', 'Não foi possível limpar a pasta.');
            }
          },
        },
      ],
    );
  };

  const handleGerenciarCameraShot = async () => {
    Alert.alert(
      'Desinstalar CameraShot',
      'O app abrirá a tela de configurações do CameraShot. Toque no botão "Desinstalar" para remover o aplicativo.',
      [
        { text: 'Cancelar', style: 'cancel' },
        {
          text: 'ABRIR CONFIGURAÇÕES',
          onPress: async () => {
            if (Platform.OS === 'android') {
              try {
                await IntentLauncher.startActivity({
                  action: 'android.settings.APPLICATION_DETAILS_SETTINGS',
                  data: `package:${CAMERASHOT_PACKAGE}`,
                });
              } catch {
                Linking.openURL(`package:${CAMERASHOT_PACKAGE}`).catch(() => {
                  Alert.alert('Erro', 'Não foi possível abrir as configurações.');
                });
              }
            }
          },
        },
      ],
    );
  };

  if (loading) {
    return (
      <View style={[styles.container, styles.center]}>
        <StatusBar barStyle="light-content" translucent backgroundColor="transparent" />
        <Image source={FM_LOGO} style={styles.loadingLogo} resizeMode="contain" />
        <ActivityIndicator size="large" color={C.azulClaro} style={styles.loadingIndicator} />
        <Text style={styles.loadingText}>Sincronizando com a Futuremedia…</Text>
      </View>
    );
  }

  const lateral = (
    <View
      style={[
        styles.lateral,
        { paddingTop: insets.top + 32, paddingBottom: insets.bottom + 28 },
      ]}
    >
      <Image source={FM_LOGO} style={styles.lateralLogo} resizeMode="contain" />

      <View style={styles.cardCamera}>
        <Text style={styles.rotulo}>APLICATIVO DE FOTO</Text>
        <View style={styles.cameraLinha}>
          <View style={styles.iconeQuadrado44}>
            <IconeCamera cor={C.azulClaro} />
          </View>
          <View style={styles.cameraTextos}>
            <Text style={styles.cameraNome}>CameraShot</Text>
            <View style={styles.cameraStatus}>
              <View
                style={[
                  styles.ponto,
                  { backgroundColor: isCameraShotInstalled ? C.verde : C.vermelho },
                ]}
              />
              <Text
                style={[
                  styles.cameraStatusTexto,
                  { color: isCameraShotInstalled ? C.verde : C.vermelho },
                ]}
              >
                {isCameraShotInstalled ? 'Instalado' : 'Não instalado'}
              </Text>
            </View>
          </View>
        </View>
        {isCameraShotInstalled && (
          <View style={styles.linhaBotoes}>
            <Botao
              titulo="Abrir"
              onPress={() => abrirApp(CAMERASHOT_PACKAGE)}
              style={styles.botaoCompacto}
            />
            <Botao
              titulo="Desinstalar"
              variante="vermelho"
              onPress={handleGerenciarCameraShot}
              style={[styles.botaoCompacto, styles.botaoDesinstalar]}
            />
          </View>
        )}
      </View>

      <View style={styles.flex1} />

      <View style={styles.downloadsInfo}>
        <Text style={styles.rotulo}>DOWNLOADS NO ROBÔ</Text>
        <Text style={styles.downloadsTexto}>
          {espacoUsado.arquivos === 0
            ? 'Nenhum APK baixado'
            : `${espacoUsado.arquivos} ${espacoUsado.arquivos === 1 ? 'APK' : 'APKs'} · ${formatarMB(espacoUsado.bytes)}`}
        </Text>
      </View>

      <View style={styles.acoesLaterais}>
        <Botao
          titulo="Sincronizar"
          onPress={buscarEventos}
          disabled={isDownloading}
          icone={<IconeSincronizar cor="#FFFFFF" />}
          style={styles.botaoSincronizar}
        />
        <Botao
          titulo="Limpar downloads"
          variante="perigo"
          onPress={limparPastaApks}
          disabled={isDownloading}
          icone={<IconeLixeira cor={C.vermelho} />}
        />
      </View>
    </View>
  );

  const renderApk = ({ item }: { item: InfoAPK }) => {
    const info = appsInfo[item.nome];
    const baixando = download?.nome === item.nome;
    const instalado = !!info?.installed;
    const baixado = !!baixados[item.nome];

    if (baixando && download) {
      const pct =
        download.contentLength > 0
          ? Math.floor((download.bytesWritten / download.contentLength) * 100)
          : 0;
      return (
        <View style={[styles.apkLinha, styles.apkLinhaAtiva]}>
          <View style={[styles.iconeQuadrado52, { backgroundColor: C.azulTint }]}>
            <IconeDownload cor={C.azulClaro} />
          </View>
          <View style={styles.apkTextos}>
            <Text style={styles.apkNome} numberOfLines={1}>{item.nome}</Text>
            <View style={styles.progressoTrilho}>
              <View style={[styles.progressoBarra, { width: `${pct}%` }]} />
            </View>
            <Text style={styles.apkMeta}>
              {download.contentLength > 0
                ? `${formatarMB(download.bytesWritten)} de ${formatarMB(download.contentLength)}`
                : 'Iniciando…'}
            </Text>
          </View>
          <Etiqueta texto={`Baixando ${pct}%`} cor="#7DD3FC" fundo="rgba(51,169,224,0.16)" />
          <Botao
            titulo="Cancelar"
            variante="secundario"
            onPress={cancelarDownload}
            style={styles.botaoLargo}
          />
        </View>
      );
    }

    const meta = `${formatarTamanho(item.tamanho)} · enviado em ${item.data}`;
    const acao = () => handleDownloadEInstalacaoDireta(item.url, item.nome);

    let icone: React.ReactNode;
    let fundoIcone: string;
    let etiqueta: React.ReactNode;
    let botoes: React.ReactNode;

    if (instalado) {
      icone = <IconeCelular cor={C.verde} />;
      fundoIcone = 'rgba(74,222,128,0.12)';
      etiqueta = <Etiqueta texto="Instalado" cor={C.verde} fundo="rgba(74,222,128,0.14)" />;
      botoes = info.launchable ? (
        <View style={styles.linhaBotoes}>
          <Botao titulo="Reinstalar" variante="secundario" onPress={acao} disabled={isDownloading} style={styles.botaoMedio} />
          <Botao
            titulo="Abrir"
            onPress={() => abrirApp(info.packageName)}
            icone={<IconePlay cor="#FFFFFF" />}
            style={styles.botaoMedio}
          />
        </View>
      ) : (
        <Botao titulo="Reinstalar" variante="secundario" onPress={acao} disabled={isDownloading} style={styles.botaoLargo} />
      );
    } else if (baixado) {
      icone = <IconePacote cor={C.amarelo} />;
      fundoIcone = 'rgba(253,224,71,0.12)';
      etiqueta = <Etiqueta texto="Pronto para instalar" cor={C.amarelo} fundo="rgba(253,224,71,0.14)" />;
      botoes = <Botao titulo="Instalar" onPress={acao} disabled={isDownloading} style={styles.botaoLargo} />;
    } else {
      icone = <IconeNuvem cor={C.textoMudo} />;
      fundoIcone = 'rgba(148,163,184,0.12)';
      etiqueta = <Etiqueta texto="Não baixado" cor={C.textoClaro} fundo="rgba(148,163,184,0.12)" />;
      botoes = <Botao titulo="Baixar" variante="destaque" onPress={acao} disabled={isDownloading} style={styles.botaoLargo} />;
    }

    return (
      <View style={styles.apkLinha}>
        <View style={[styles.iconeQuadrado52, { backgroundColor: fundoIcone }]}>{icone}</View>
        <View style={styles.apkTextos}>
          <Text style={styles.apkNome} numberOfLines={1}>{item.nome}</Text>
          <Text style={styles.apkMeta}>{meta}</Text>
        </View>
        {etiqueta}
        {botoes}
      </View>
    );
  };

  const conteudo = pastaSelecionada ? (
    <View style={[styles.conteudo, { paddingTop: insets.top + 32 }]}>
      <View style={styles.cabecalhoEvento}>
        <TouchableOpacity
          onPress={() => setPastaSelecionada(null)}
          style={styles.botaoVoltar}
          accessibilityLabel="Voltar para eventos"
        >
          <IconeSeta cor={C.textoSuave} tamanho={20} voltar />
          <Text style={styles.botaoVoltarTexto}>Eventos</Text>
        </TouchableOpacity>
        <View style={styles.flex1}>
          <Text style={styles.tituloEvento} numberOfLines={1}>
            {pastaSelecionada.nome_evento}
          </Text>
          <Text style={styles.subtitulo}>
            {pastaSelecionada.apks.length}{' '}
            {pastaSelecionada.apks.length === 1 ? 'aplicativo' : 'aplicativos'} neste evento
          </Text>
        </View>
      </View>

      <FlatList
        key="lista-apks"
        data={pastaSelecionada.apks}
        keyExtractor={item => item.nome}
        renderItem={renderApk}
        ItemSeparatorComponent={SeparadorLista}
        contentContainerStyle={{ paddingBottom: insets.bottom + 40 }}
        ListEmptyComponent={
          <Text style={styles.vazio}>Nenhum aplicativo neste evento.</Text>
        }
      />
    </View>
  ) : (
    <View style={[styles.conteudo, styles.conteudoInicio, { paddingTop: insets.top + 40 }]}>
      <View style={styles.cabecalhoInicio}>
        <Text style={styles.tituloInicio}>Eventos</Text>
        <Text style={styles.subtitulo}>
          {eventos.length} {eventos.length === 1 ? 'evento disponível' : 'eventos disponíveis'}
          {ultimaSincronizacao ? ` · sincronizado às ${formatarHora(ultimaSincronizacao)}` : ''}
        </Text>
      </View>

      <FlatList
        key="grade-eventos"
        data={eventos}
        keyExtractor={item => item.id}
        numColumns={3}
        columnWrapperStyle={styles.gradeLinha}
        contentContainerStyle={[styles.grade, { paddingBottom: insets.bottom + 40 }]}
        renderItem={({ item }) => (
          <TouchableOpacity
            style={[styles.cardEvento, { width: larguraCardEvento }]}
            onPress={() => setPastaSelecionada(item)}
            activeOpacity={0.75}
          >
            <View style={styles.cardEventoTopo}>
              <View style={styles.iconeQuadrado48}>
                <IconePasta cor={C.azulClaro} />
              </View>
              <IconeSeta cor="#5B7A99" />
            </View>
            <View style={styles.cardEventoTextos}>
              <Text style={styles.cardEventoNome} numberOfLines={1}>
                {item.nome_evento}
              </Text>
              <Text style={styles.cardEventoMeta}>
                {item.quantidade} {item.quantidade === 1 ? 'APK' : 'APKs'}
              </Text>
            </View>
          </TouchableOpacity>
        )}
        ListEmptyComponent={
          <Text style={styles.vazio}>
            Nenhum evento encontrado. Toque em Sincronizar para tentar de novo.
          </Text>
        }
      />
    </View>
  );

  return (
    <View style={styles.container}>
      <StatusBar barStyle="light-content" translucent backgroundColor="transparent" />
      {lateral}
      {conteudo}
    </View>
  );
}

const SeparadorLista = () => <View style={styles.separador} />;

export default function App() {
  return (
    <SafeAreaProvider>
      <MainApp />
    </SafeAreaProvider>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, flexDirection: 'row', backgroundColor: C.fundo },
  center: { flexDirection: 'column', justifyContent: 'center', alignItems: 'center' },
  flex1: { flex: 1 },

  loadingLogo: { height: 48, width: 240 },
  loadingIndicator: { marginTop: 28 },
  loadingText: {
    marginTop: 18,
    color: C.textoMudo,
    fontFamily: F.semibold,
    fontSize: 15,
  },

  // Coluna lateral
  lateral: {
    width: 288,
    paddingHorizontal: 24,
    backgroundColor: C.lateral,
    borderRightWidth: 1,
    borderRightColor: 'rgba(255,255,255,0.06)',
    gap: 28,
  },
  lateralLogo: { width: 170, height: 24 },
  cardCamera: {
    backgroundColor: C.card,
    borderWidth: 1,
    borderColor: C.borda,
    borderRadius: 18,
    padding: 18,
    gap: 14,
  },
  rotulo: {
    fontFamily: F.bold,
    fontSize: 11,
    letterSpacing: 1.4,
    color: C.textoMudo,
  },
  cameraLinha: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  cameraTextos: { gap: 4 },
  cameraNome: { fontFamily: F.titulo, fontSize: 17, color: C.texto },
  cameraStatus: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  cameraStatusTexto: { fontFamily: F.semibold, fontSize: 13 },
  ponto: { width: 8, height: 8, borderRadius: 4 },
  linhaBotoes: { flexDirection: 'row', gap: 8 },
  downloadsInfo: { gap: 6, paddingHorizontal: 4 },
  downloadsTexto: { fontFamily: F.regular, fontSize: 14, color: C.textoClaro },
  acoesLaterais: { gap: 10 },
  botaoSincronizar: { height: 52 },

  // Botões
  botao: {
    height: 48,
    paddingHorizontal: 18,
    borderRadius: 12,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 8,
  },
  botao_primario: { backgroundColor: C.azul },
  botao_secundario: { borderWidth: 1, borderColor: C.bordaForte },
  botao_destaque: {
    backgroundColor: 'rgba(0,139,204,0.12)',
    borderWidth: 1,
    borderColor: 'rgba(124,200,238,0.45)',
  },
  botao_perigo: { borderWidth: 1, borderColor: 'rgba(248,113,113,0.35)' },
  botao_vermelho: { backgroundColor: '#DC2626' },
  botaoDesativado: { opacity: 0.4 },
  botaoTexto: { fontFamily: F.bold, fontSize: 15 },
  botaoTexto_primario: { color: '#FFFFFF' },
  botaoTexto_secundario: { color: C.textoSuave, fontFamily: F.semibold, fontSize: 14 },
  botaoTexto_destaque: { color: '#B5E2F7' },
  botaoTexto_perigo: { color: C.vermelho, fontFamily: F.semibold, fontSize: 14 },
  botaoTexto_vermelho: { color: '#FFFFFF', fontSize: 14 },
  botaoMedio: { minWidth: 120 },
  botaoCompacto: { flex: 1, paddingHorizontal: 8 },
  botaoDesinstalar: { flex: 1.4 },
  botaoLargo: { width: 248 },

  // Conteúdo
  conteudo: { flex: 1, paddingHorizontal: 44, gap: 22 },
  conteudoInicio: { gap: 28 },
  cabecalhoInicio: { gap: 6 },
  tituloInicio: {
    fontFamily: F.titulo,
    fontSize: 34,
    color: C.texto,
    letterSpacing: -0.5,
  },
  subtitulo: { fontFamily: F.regular, fontSize: 15, color: C.textoMudo },
  vazio: {
    fontFamily: F.semibold,
    fontSize: 15,
    color: C.textoMudo,
    marginTop: 40,
  },

  // Grade de eventos
  grade: { gap: 20 },
  gradeLinha: { gap: 20 },
  cardEvento: {
    height: 184,
    padding: 22,
    borderRadius: 20,
    backgroundColor: C.card,
    borderWidth: 1,
    borderColor: C.borda,
    justifyContent: 'space-between',
  },
  cardEventoTopo: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
  },
  cardEventoTextos: { gap: 6 },
  cardEventoNome: { fontFamily: F.titulo, fontSize: 23, color: C.texto },
  cardEventoMeta: { fontFamily: F.regular, fontSize: 14, color: C.textoMudo },

  // Tela do evento
  cabecalhoEvento: { flexDirection: 'row', alignItems: 'center', gap: 20 },
  botaoVoltar: {
    height: 48,
    paddingLeft: 12,
    paddingRight: 18,
    borderRadius: 14,
    borderWidth: 1,
    borderColor: C.bordaForte,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  botaoVoltarTexto: { fontFamily: F.semibold, fontSize: 15, color: C.textoSuave },
  tituloEvento: {
    fontFamily: F.titulo,
    fontSize: 32,
    color: C.texto,
    letterSpacing: -0.5,
  },
  separador: { height: 12 },
  apkLinha: {
    minHeight: 92,
    paddingVertical: 16,
    paddingHorizontal: 20,
    borderRadius: 18,
    backgroundColor: C.card,
    borderWidth: 1,
    borderColor: C.borda,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 18,
  },
  apkLinhaAtiva: { borderColor: 'rgba(124,200,238,0.35)' },
  apkTextos: { flex: 1, minWidth: 0, gap: 6 },
  apkNome: { fontFamily: F.semibold, fontSize: 17, color: C.texto },
  apkMeta: { fontFamily: F.regular, fontSize: 13, color: C.textoMudo },
  progressoTrilho: {
    height: 6,
    maxWidth: 420,
    borderRadius: 3,
    backgroundColor: 'rgba(255,255,255,0.1)',
    overflow: 'hidden',
  },
  progressoBarra: { height: '100%', borderRadius: 3, backgroundColor: '#33A9E0' },
  etiqueta: { paddingVertical: 6, paddingHorizontal: 12, borderRadius: 999 },
  etiquetaTexto: { fontFamily: F.bold, fontSize: 13 },

  // Quadrados de ícone
  iconeQuadrado44: {
    width: 44,
    height: 44,
    borderRadius: 12,
    backgroundColor: C.azulTint,
    alignItems: 'center',
    justifyContent: 'center',
  },
  iconeQuadrado48: {
    width: 48,
    height: 48,
    borderRadius: 14,
    backgroundColor: C.azulTint,
    alignItems: 'center',
    justifyContent: 'center',
  },
  iconeQuadrado52: {
    width: 52,
    height: 52,
    borderRadius: 14,
    alignItems: 'center',
    justifyContent: 'center',
  },
});
