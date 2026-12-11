package com.gochaapp

import com.facebook.react.BaseReactPackage
import com.facebook.react.ReactApplication
import com.facebook.react.bridge.NativeModule
import com.facebook.react.bridge.ReactApplicationContext
import com.facebook.react.bridge.ReactContextBaseJavaModule
import com.facebook.react.bridge.ReactMethod
import com.facebook.react.bridge.UiThreadUtil
import com.facebook.react.module.model.ReactModuleInfo
import com.facebook.react.module.model.ReactModuleInfoProvider

/**
 * Reloads the JavaScript bundle (src/i18n/appReload.ts). A new layout
 * direction (I18nManager.forceRTL) only takes effect after a reload, and
 * React Native's DevSettings reload does nothing in release builds.
 */
class AppReloadModule(context: ReactApplicationContext) : ReactContextBaseJavaModule(context) {
  override fun getName(): String = NAME

  @ReactMethod
  fun reload(reason: String) {
    val application = reactApplicationContext.applicationContext as? ReactApplication ?: return
    UiThreadUtil.runOnUiThread { application.reactHost?.reload(reason) }
  }

  companion object {
    const val NAME = "GochaAppReload"
  }
}

class AppReloadPackage : BaseReactPackage() {
  override fun getModule(name: String, reactContext: ReactApplicationContext): NativeModule? =
      if (name == AppReloadModule.NAME) AppReloadModule(reactContext) else null

  override fun getReactModuleInfoProvider(): ReactModuleInfoProvider = ReactModuleInfoProvider {
    mapOf(
        AppReloadModule.NAME to
            ReactModuleInfo(
                AppReloadModule.NAME,
                AppReloadModule::class.java.name,
                false, // canOverrideExistingModule
                false, // needsEagerInit
                false, // isCxxModule
                false, // isTurboModule
            ))
  }
}
