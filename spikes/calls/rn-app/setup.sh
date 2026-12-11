#!/usr/bin/env bash
# 1B-01 spike: builds a throwaway RN 0.87 app (same RN/React/New Architecture/Hermes as mobile/gocha-app)
# with the LiveKit RN SDK, outside the repo, so the shipped app's dependencies stay untouched.
# Covers Android and the iOS simulator.
# Usage: ./setup.sh <empty work dir>   then follow ../README.md.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
WORK="${1:?work dir}"

npx --yes @react-native-community/cli@20.2.0 init CallsSpike --version 0.87.0 \
  --directory "$WORK" --skip-git-init --install-pods false --pm npm
cd "$WORK"
npm install @livekit/react-native@3.2.0 @livekit/react-native-webrtc@150.2.0 livekit-client@2.26.3

cp "$HERE/App.tsx" "$HERE/index.js" .

# Native setup from the @livekit/react-native README.
APP=android/app/src/main
perl -0pi -e 's|(<uses-permission android:name="android.permission.INTERNET" />)|$1\n    <uses-permission android:name="android.permission.CAMERA" />\n    <uses-permission android:name="android.permission.RECORD_AUDIO" />\n    <uses-permission android:name="android.permission.MODIFY_AUDIO_SETTINGS" />\n    <uses-permission android:name="android.permission.ACCESS_NETWORK_STATE" />|' \
  "$APP/AndroidManifest.xml"
perl -0pi -e 's|(import android.app.Application)|$1\nimport com.livekit.reactnative.LiveKitReactNative\nimport com.livekit.reactnative.audio.AudioType|; s|(    super.onCreate\(\))|    LiveKitReactNative.setup(this, AudioType.CommunicationAudioType())\n$1|' \
  "$APP/java/com/callsspike/MainApplication.kt"

# iOS (simulator): the LiveKitWebRTC pod is no longer on CocoaPods trunk, so add LiveKit's spec repo.
perl -0pi -e "s|^|source 'https://github.com/livekit/podspecs.git'\nsource 'https://cdn.cocoapods.org/'\n\n|" ios/Podfile
perl -0pi -e 's|(import UIKit)|$1\nimport livekit_react_native\nimport livekit_react_native_webrtc|; s|(    let delegate = ReactNativeDelegate\(\))|    LivekitReactNative.setup()\n$1|' \
  ios/CallsSpike/AppDelegate.swift
perl -0pi -e 's|(<key>NSAppTransportSecurity</key>)|<key>NSCameraUsageDescription</key>\n\t<string>Spike camera</string>\n\t<key>NSMicrophoneUsageDescription</key>\n\t<string>Spike microphone</string>\n\t$1|' \
  ios/CallsSpike/Info.plist

echo "Done. Write config.json (see README), then run-android, or pod install and build for the simulator."
