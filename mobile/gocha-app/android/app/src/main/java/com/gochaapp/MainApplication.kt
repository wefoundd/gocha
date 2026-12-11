package com.gochaapp

import android.app.Application
import com.facebook.react.PackageList
import com.facebook.react.ReactApplication
import com.facebook.react.ReactHost
import com.facebook.react.ReactNativeApplicationEntryPoint.loadReactNative
import com.facebook.react.defaults.DefaultReactHost.getDefaultReactHost
import com.livekit.reactnative.LiveKitReactNative
import com.livekit.reactnative.audio.AudioType
import io.livekit.reactnative.webrtc.WebRTCModuleOptions

class MainApplication : Application(), ReactApplication {

  override val reactHost: ReactHost by lazy {
    getDefaultReactHost(
      context = applicationContext,
      packageList =
        PackageList(this).packages.apply {
          // Packages that cannot be autolinked yet can be added manually here, for example:
          // add(MyReactNativePackage())
        },
    )
  }

  override fun onCreate() {
    // Calls (1B-05): LiveKit's WebRTC audio setup, voice-call audio routing.
    LiveKitReactNative.setup(this, AudioType.CommunicationAudioType())
    // No screen sharing: its foreground service is also removed from the manifest.
    WebRTCModuleOptions.getInstance().enableMediaProjectionService = false
    super.onCreate()
    loadReactNative(this)
  }
}
