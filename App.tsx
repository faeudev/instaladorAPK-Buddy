import React, { useEffect, useState, useCallback } from 'react';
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
} from 'react-native';
import {
  SafeAreaProvider,
  useSafeAreaInsets,
} from 'react-native-safe-area-context';
import * as RNFS from '@dr.pogodin/react-native-fs';
import FileViewer from 'react-native-file-viewer';
import IntentLauncher from 'react-native-intent-launcher';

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

function MainApp() {
  const [eventos, setEventos] = useState<Evento[]>([]);
  const [loading, setLoading] = useState(true);
  const [pastaSelecionada, setPastaSelecionada] = useState<Evento | null>(null);
  const [downloadProgress, setDownloadProgress] = useState(0);
  const [isDownloading, setIsDownloading] = useState(false);

  const insets = useSafeAreaInsets();

  const buscarEventos = useCallback(async () => {
    try {
      setLoading(true);
      const res = await fetch(
        'https://roboparaeventos.com.br/dev/uploadBuddy/',
      );
      const data = await res.json();
      if (Array.isArray(data)) {
        setEventos(data);
      } else {
        setEventos([]);
      }
    } catch (err) {
      console.error('Erro ao buscar eventos:', err);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    buscarEventos();
  }, [buscarEventos]);

  // Sincroniza a pasta selecionada com os dados recém-carregados da API
  useEffect(() => {
    if (pastaSelecionada) {
      const pastaAtualizada = eventos.find(e => e.id === pastaSelecionada.id);
      if (pastaAtualizada) {
        setPastaSelecionada(pastaAtualizada);
      }
    }
  }, [eventos, pastaSelecionada?.id]);

  const handleDownloadEInstalacaoDireta = async (url: string, nome: string) => {
    if (isDownloading) return;

    try {
      setIsDownloading(true);
      setDownloadProgress(0);

      const downloadDest = `${RNFS.ExternalCachesDirectoryPath}/${nome}`;

      const options = {
        fromUrl: url,
        toFile: downloadDest,
        background: true,
        progress: (res: any) => {
          if (res.contentLength > 0) {
            let percent = (res.bytesWritten / res.contentLength) * 100;
            setDownloadProgress(Math.floor(percent));
          }
        },
      };

      const downloadResult = await RNFS.downloadFile(options).promise;

      if (downloadResult.statusCode === 200) {
        setDownloadProgress(100);
        setTimeout(async () => {
          try {
            await FileViewer.open(downloadDest, { displayName: nome });
          } catch (e) {
            Alert.alert(
              'Download Concluído',
              'O arquivo foi baixado. Toque para instalar nas notificações ou pasta de Downloads.',
            );
          } finally {
            setIsDownloading(false);
          }
        }, 500);
      } else {
        throw new Error(`Status ${downloadResult.statusCode}`);
      }
    } catch (e) {
      setIsDownloading(false);
      Alert.alert('Erro', 'Falha no download.');
    }
  };

  const handleDesinstalar = async () => {
    const packageName = 'com.bynexti.camerashot';

    Alert.alert(
      'Gerenciar CameraShot',
      'O app abrirá a tela de configurações do CameraShot. Toque no botão "Desinstalar" para remover o aplicativo.',
      [
        { text: 'Cancelar', style: 'cancel' },
        {
          text: 'ABRIR CONFIGURAÇÕES',
          onPress: () => {
            if (Platform.OS === 'android') {
              try {
                // O IntentLauncher é a forma oficial de disparar ações do sistema Android
                // Ele ignora as restrições do Linking e abre a tela de App Info diretamente
                IntentLauncher.startActivity({
                  action: 'android.settings.APPLICATION_DETAILS_SETTINGS',
                  data: `package:${packageName}`,
                });
              } catch (e) {
                // Fallback via Linking se o Launcher falhar
                Linking.openURL(`package:${packageName}`).catch(() => {
                  Alert.alert(
                    'Erro',
                    'Não foi possível abrir as configurações.',
                  );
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
        <StatusBar barStyle="light-content" backgroundColor="#174786" />
        <ActivityIndicator size="large" color="#174786" />
        <Text style={styles.loadingText}>Sincronizando...</Text>
      </View>
    );
  }

  if (pastaSelecionada) {
    return (
      <View
        style={[
          styles.container,
          { paddingTop: insets.top, paddingBottom: insets.bottom },
        ]}
      >
        <StatusBar barStyle="light-content" backgroundColor="#174786" />
        <View style={styles.header}>
          <TouchableOpacity
            onPress={() => setPastaSelecionada(null)}
            style={styles.backButton}
          >
            <Text style={styles.backButtonText}>← Voltar</Text>
          </TouchableOpacity>
          <Text style={styles.headerTitlePasta}>
            {pastaSelecionada.nome_evento}
          </Text>
          <TouchableOpacity
            onPress={buscarEventos}
            style={styles.refreshButton}
            disabled={isDownloading}
          >
            <Text style={styles.refreshButtonText}>🔄</Text>
          </TouchableOpacity>
        </View>

        {isDownloading && (
          <View style={styles.progressContainer}>
            <Text style={styles.progressText}>
              Baixando: {downloadProgress}%
            </Text>
            <View style={styles.progressBar}>
              <View
                style={[styles.progressFill, { width: `${downloadProgress}%` }]}
              />
            </View>
          </View>
        )}

        <FlatList
          data={pastaSelecionada.apks}
          keyExtractor={item => item.nome}
          renderItem={({ item }) => (
            <View style={styles.apkCard}>
              <View style={styles.apkInfo}>
                <Text style={styles.apkName}>{item.nome}</Text>
                <Text style={styles.apkDetails}>
                  {item.tamanho} • {item.data}
                </Text>
              </View>
              <TouchableOpacity
                style={[
                  styles.downloadButton,
                  isDownloading && styles.disabledButton,
                ]}
                onPress={() =>
                  handleDownloadEInstalacaoDireta(item.url, item.nome)
                }
                disabled={isDownloading}
              >
                <Text style={styles.downloadButtonText}>Baixar eInstalar</Text>
              </TouchableOpacity>
            </View>
          )}
          contentContainerStyle={styles.listContent}
        />

        <View style={styles.footer}>
          <TouchableOpacity
            style={styles.bigUninstallButton}
            onPress={handleDesinstalar}
          >
            <Text style={styles.bigUninstallButtonText}>
              DESINSTALAR O APLICATIVO DE FOTO - (CAMERASHOT)
            </Text>
          </TouchableOpacity>
        </View>
      </View>
    );
  }

  return (
    <View
      style={[
        styles.container,
        { paddingTop: insets.top, paddingBottom: insets.bottom },
      ]}
    >
      <StatusBar barStyle="light-content" backgroundColor="#174786" />
      <View style={styles.header}>
        <Text style={styles.headerTitle}>Instalador de APK - Buddy</Text>
        <TouchableOpacity onPress={buscarEventos} style={styles.refreshButton}>
          <Text style={styles.refreshButtonText}>Sincronizar</Text>
        </TouchableOpacity>
      </View>

      <FlatList
        data={eventos}
        keyExtractor={item => item.id}
        renderItem={({ item }) => (
          <TouchableOpacity
            style={styles.folderCard}
            onPress={() => setPastaSelecionada(item)}
          >
            <View style={styles.folderIconContainer}>
              <Text style={styles.folderIcon}>📁</Text>
            </View>
            <View style={styles.folderTextContainer}>
              <Text style={styles.folderName}>{item.nome_evento}</Text>
              <Text style={styles.folderCount}>{item.quantidade} APK(s)</Text>
            </View>
            <Text style={styles.arrow}>❯</Text>
          </TouchableOpacity>
        )}
        ListEmptyComponent={
          <View style={styles.center}>
            <Text style={styles.emptyText}>Nenhuma pasta encontrada.</Text>
          </View>
        }
        contentContainerStyle={styles.listContent}
      />
    </View>
  );
}

export default function App() {
  return (
    <SafeAreaProvider>
      <MainApp />
    </SafeAreaProvider>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1, backgroundColor: '#F1EFEB' },
  center: { flex: 1, justifyContent: 'center', alignItems: 'center' },
  header: {
    padding: 16,
    backgroundColor: '#174786',
    flexDirection: 'row',
    alignItems: 'center',
    elevation: 4,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.15,
    shadowRadius: 3,
  },
  headerTitle: {
    fontSize: 19,
    fontWeight: '700',
    color: '#FFFFFF',
    flex: 1,
    textAlign: 'center',
    letterSpacing: 0.5,
  },
  headerTitlePasta: {
    fontSize: 19,
    fontWeight: '700',
    color: '#FFFFFF',
    flex: 1,
    textAlign: 'center',
    letterSpacing: 0.5,
  },
  backButton: { padding: 5, position: 'absolute', left: 15, zIndex: 1 },
  backButtonText: { color: '#FFFFFF', fontWeight: '600', fontSize: 16 },
  refreshButton: { padding: 5, position: 'absolute', right: 15, zIndex: 1 },

  refreshButtonText: {
    backgroundColor: '#FFFFFF',
    padding: 6,
    borderRadius: 6,
    paddingHorizontal: 12,
    color: '#174786',
    fontWeight: '600',
    fontSize: 16,
  },
  listContent: { padding: 15 },
  loadingText: {
    marginTop: 12,
    color: '#174786',
    fontWeight: '700',
    fontSize: 16,
  },
  emptyText: { color: '#2e2f35', marginTop: 50, fontWeight: '600' },
  progressContainer: {
    padding: 15,
    backgroundColor: '#FFFFFF',
    borderBottomWidth: 1,
    borderBottomColor: '#eee',
    elevation: 1,
  },
  progressText: {
    fontSize: 14,
    marginBottom: 8,
    color: '#2e2f35',
    fontWeight: '700',
  },
  progressBar: {
    height: 10,
    backgroundColor: '#F1EFEB',
    borderRadius: 5,
    overflow: 'hidden',
  },
  progressFill: { height: '100%', backgroundColor: '#008BCC' },
  folderCard: {
    backgroundColor: '#FFFFFF',
    padding: 18,
    borderRadius: 12,
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
    elevation: 2,
    shadowColor: '#174786',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.08,
    shadowRadius: 2,
  },
  folderIconContainer: { marginRight: 15 },
  folderIcon: { fontSize: 30 },
  folderTextContainer: { flex: 1 },
  folderName: { fontSize: 16, fontWeight: '700', color: '#2e2f35' },
  folderCount: {
    fontSize: 12,
    color: '#174786',
    marginTop: 4,
    fontWeight: '600',
  },
  arrow: { color: '#008BCC', fontSize: 18, fontWeight: 'bold' },
  apkCard: {
    backgroundColor: '#FFFFFF',
    padding: 18,
    borderRadius: 12,
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 12,
    borderLeftWidth: 5,
    borderLeftColor: '#008BCC',
    elevation: 2,
    shadowColor: '#174786',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.08,
    shadowRadius: 2,
  },
  apkInfo: { flex: 1 },
  apkName: { fontSize: 15, fontWeight: '700', color: '#2e2f35' },
  apkDetails: { fontSize: 12, color: '#4A4D59', marginTop: 4 },
  downloadButton: {
    backgroundColor: '#008BCC',
    paddingVertical: 10,
    paddingHorizontal: 18,
    borderRadius: 8,
    elevation: 1,
  },
  disabledButton: { backgroundColor: '#ccc' },
  downloadButtonText: {
    color: '#FFFFFF',
    fontWeight: '700',
    fontSize: 13,
    textTransform: 'uppercase',
    letterSpacing: 0.5,
  },
  footer: {
    padding: 15,
    backgroundColor: '#FFFFFF',
    borderTopWidth: 1,
    borderTopColor: '#eee',
  },
  bigUninstallButton: {
    backgroundColor: '#ef4444',
    padding: 18,
    borderRadius: 14,
    justifyContent: 'center',
    alignItems: 'center',
    borderWidth: 1.5,
    borderColor: '#ef4444',
    elevation: 4,
    shadowColor: '#ef4444',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.1,
    shadowRadius: 2,
  },
  bigUninstallButtonText: {
    color: 'white',
    fontWeight: '800',
    fontSize: 15,
    letterSpacing: 0.5,
  },
});
