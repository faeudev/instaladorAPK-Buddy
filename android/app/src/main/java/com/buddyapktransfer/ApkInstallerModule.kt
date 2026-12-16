package com.buddyapktransfer

import android.content.ClipData
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.provider.Settings
import androidx.core.content.FileProvider
import com.facebook.react.bridge.Arguments
import com.facebook.react.bridge.Promise
import com.facebook.react.bridge.ReactApplicationContext
import com.facebook.react.bridge.ReactContextBaseJavaModule
import com.facebook.react.bridge.ReactMethod
import java.io.File

class ApkInstallerModule(
    reactContext: ReactApplicationContext
) : ReactContextBaseJavaModule(reactContext) {

  override fun getName(): String = "ApkInstaller"

  @ReactMethod
  fun canRequestPackageInstalls(promise: Promise) {
    try {
      val permitido =
          Build.VERSION.SDK_INT < Build.VERSION_CODES.O ||
              reactApplicationContext.packageManager.canRequestPackageInstalls()
      promise.resolve(permitido)
    } catch (error: Exception) {
      promise.reject(
          "INSTALL_PERMISSION_CHECK_FAILED",
          "Não foi possível verificar a permissão para instalar APKs.",
          error,
      )
    }
  }

  @ReactMethod
  fun openUnknownSourcesSettings(promise: Promise) {
    try {
      if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) {
        promise.resolve("not_required")
        return
      }

      val packageUri = Uri.parse("package:${reactApplicationContext.packageName}")
      val specificIntent = Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, packageUri)
      val intent =
          if (specificIntent.resolveActivity(reactApplicationContext.packageManager) != null) {
            specificIntent
          } else {
            Intent(Settings.ACTION_SECURITY_SETTINGS)
          }

      val activity = reactApplicationContext.currentActivity
      if (activity != null) {
        activity.startActivity(intent)
      } else {
        intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        reactApplicationContext.startActivity(intent)
      }
      promise.resolve("opened")
    } catch (error: Exception) {
      promise.reject(
          "INSTALL_SETTINGS_OPEN_FAILED",
          "Não foi possível abrir as configurações de instalação do Android.",
          error,
      )
    }
  }

  @ReactMethod
  fun getApkInfo(path: String, promise: Promise) {
    try {
      val apkFile = File(path)
      if (!apkFile.isFile) {
        promise.resolve(null)
        return
      }

      val packageManager = reactApplicationContext.packageManager
      val archiveInfo =
          if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            packageManager.getPackageArchiveInfo(path, PackageManager.PackageInfoFlags.of(0))
          } else {
            @Suppress("DEPRECATION") packageManager.getPackageArchiveInfo(path, 0)
          }
      val packageName = archiveInfo?.packageName
      if (packageName == null) {
        promise.resolve(null)
        return
      }

      val result =
          Arguments.createMap().apply {
            putString("packageName", packageName)
            putBoolean("installed", isInstalled(packageName))
            putBoolean(
                "launchable", packageManager.getLaunchIntentForPackage(packageName) != null)
          }
      promise.resolve(result)
    } catch (error: Exception) {
      promise.reject("APK_INFO_FAILED", "Não foi possível ler as informações do APK.", error)
    }
  }

  @ReactMethod
  fun openApp(packageName: String, promise: Promise) {
    try {
      val intent = reactApplicationContext.packageManager.getLaunchIntentForPackage(packageName)
      if (intent == null) {
        promise.reject("APP_NOT_LAUNCHABLE", "Este aplicativo não pode ser aberto pelo Buddy.")
        return
      }

      val activity = reactApplicationContext.currentActivity
      if (activity != null) {
        activity.startActivity(intent)
      } else {
        intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        reactApplicationContext.startActivity(intent)
      }
      promise.resolve(true)
    } catch (error: Exception) {
      promise.reject(
          "APP_OPEN_FAILED", error.message ?: "Não foi possível abrir o aplicativo.", error)
    }
  }

  private fun isInstalled(packageName: String): Boolean =
      try {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
          reactApplicationContext.packageManager.getPackageInfo(
              packageName, PackageManager.PackageInfoFlags.of(0))
        } else {
          @Suppress("DEPRECATION")
          reactApplicationContext.packageManager.getPackageInfo(packageName, 0)
        }
        true
      } catch (_: PackageManager.NameNotFoundException) {
        false
      }

  @ReactMethod
  fun installApk(path: String, promise: Promise) {
    try {
      val apkFile = File(path)
      if (!apkFile.isFile) {
        promise.reject("APK_NOT_FOUND", "O arquivo APK baixado não foi encontrado.")
        return
      }

      if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O &&
          !reactApplicationContext.packageManager.canRequestPackageInstalls()) {
        promise.reject(
            "INSTALL_PERMISSION_REQUIRED",
            "O Buddy APK Transfer não está autorizado a instalar aplicativos.",
        )
        return
      }

      val authority = "${reactApplicationContext.packageName}.apkprovider"
      val contentUri =
          FileProvider.getUriForFile(reactApplicationContext, authority, apkFile)
      val intent =
          Intent(Intent.ACTION_VIEW).apply {
            setDataAndType(contentUri, "application/vnd.android.package-archive")
            clipData = ClipData.newRawUri("APK", contentUri)
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
          }

      if (intent.resolveActivity(reactApplicationContext.packageManager) == null) {
        promise.reject(
            "PACKAGE_INSTALLER_NOT_FOUND",
            "O software do robô não disponibilizou um instalador de pacotes compatível.",
        )
        return
      }

      val activity = reactApplicationContext.currentActivity
      if (activity != null) {
        activity.startActivity(intent)
      } else {
        intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        reactApplicationContext.startActivity(intent)
      }

      promise.resolve(true)
    } catch (error: Exception) {
      promise.reject(
          "APK_INSTALL_FAILED",
          error.message ?: "Não foi possível abrir o instalador do APK.",
          error,
      )
    }
  }
}
