declare module 'react-native-intent-launcher' {
  export interface IntentLauncherOptions {
    action?: string;
    data?: string;
    category?: string;
    type?: string;
    extra?: { [key: string]: any };
    packageName?: string;
    className?: string;
    flags?: number;
  }

  export default class IntentLauncher {
    static startActivity(options: IntentLauncherOptions): void;
  }
}
