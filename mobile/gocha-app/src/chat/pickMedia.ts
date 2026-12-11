import { Alert, Linking, PermissionsAndroid, Platform } from 'react-native';
import type * as DocumentPickerModule from '@react-native-documents/picker';
import type * as ImagePickerModule from 'react-native-image-picker';
import type { Asset, ImagePickerResponse } from 'react-native-image-picker';

export type PickedMedia = {
  /** `file://` (or Android `content://`) on native, a `blob:` URL on web. */
  uri: string;
  fileName: string;
  mimeType: string;
  /** Video length when the picker reports it (native only). */
  durationMs?: number;
};

/** Native uses the system photo picker, camera and document picker. */
export const MEDIA_PICKING_SUPPORTED = true;

// Photos are resized on the phone so a camera shot stays under the API upload
// limits (avatar 2 MB, chat image 8 MB) without a visible loss of quality.
const MAX_IMAGE_EDGE = 2048;
const IMAGE_QUALITY = 0.8;

// Loaded on first use so a screen that only imports the flag (and jest) never
// touches the native modules.
function imagePicker(): typeof ImagePickerModule {
  return require('react-native-image-picker');
}

function documentPicker(): typeof DocumentPickerModule {
  return require('@react-native-documents/picker');
}

/** Words for the camera permission messages; pass `t(...)` values. English when left out. */
export type CameraPermissionStrings = {
  offTitle: string;
  offBody: string;
  deniedTitle: string;
  deniedBody: string;
  openSettings: string;
  notNow: string;
};

const ENGLISH_CAMERA_STRINGS: CameraPermissionStrings = {
  offTitle: 'Camera access is off',
  offBody: 'To take a photo, allow Gocha to use the camera in Settings.',
  deniedTitle: 'Camera access needed',
  deniedBody: 'Gocha uses the camera only to take the photo you send. You can still send photos from your gallery.',
  openSettings: 'Open Settings',
  notNow: 'Not now',
};

function openSettingsAlert(strings: CameraPermissionStrings, title: string, message: string) {
  Alert.alert(title, message, [
    { text: strings.notNow, style: 'cancel' },
    { text: strings.openSettings, onPress: () => void Linking.openSettings() },
  ]);
}

function fallbackName(prefix: string, mimeType: string): string {
  const extension = mimeType.split('/')[1]?.split(';')[0] || 'bin';
  return `${prefix}-${Date.now()}.${extension === 'jpeg' ? 'jpg' : extension}`;
}

function fromAsset(asset: Asset | undefined, fallbackType: string): PickedMedia | null {
  if (!asset?.uri) {
    return null;
  }
  const mimeType = asset.type || fallbackType;
  return {
    uri: asset.uri,
    fileName: asset.fileName || fallbackName(mimeType.startsWith('video/') ? 'video' : 'photo', mimeType),
    mimeType,
    durationMs: typeof asset.duration === 'number' ? Math.round(asset.duration * 1000) : undefined,
  };
}

function handleImagePickerResponse(
  response: ImagePickerResponse,
  fallbackType: string,
  strings: CameraPermissionStrings = ENGLISH_CAMERA_STRINGS,
): PickedMedia | null {
  if (response.didCancel) {
    return null;
  }
  if (response.errorCode === 'permission') {
    openSettingsAlert(strings, strings.offTitle, strings.offBody);
    return null;
  }
  if (response.errorCode === 'camera_unavailable') {
    Alert.alert('No camera', 'This device has no camera available.');
    return null;
  }
  if (response.errorCode) {
    Alert.alert('Could not open media', response.errorMessage || 'Please try again.');
    return null;
  }
  return fromAsset(response.assets?.[0], fallbackType);
}

/**
 * Android: the manifest declares CAMERA (video calls, 1B-05), and then the
 * system camera app may only be launched once the permission is granted, so
 * react-native-image-picker refuses until it is asked at runtime. iOS asks on
 * first use itself (NSCameraUsageDescription).
 */
async function ensureCameraPermission(strings: CameraPermissionStrings): Promise<boolean> {
  if (Platform.OS !== 'android') {
    return true;
  }
  const permission = PermissionsAndroid.PERMISSIONS.CAMERA;
  if (await PermissionsAndroid.check(permission)) {
    return true;
  }
  const result = await PermissionsAndroid.request(permission);
  if (result === PermissionsAndroid.RESULTS.GRANTED) {
    return true;
  }
  if (result === PermissionsAndroid.RESULTS.NEVER_ASK_AGAIN) {
    // The system will not ask again: only Settings can turn it back on.
    Alert.alert(strings.offTitle, strings.offBody, [
      { text: strings.notNow, style: 'cancel' },
      { text: strings.openSettings, onPress: () => void Linking.openSettings() },
    ]);
  } else {
    Alert.alert(strings.deniedTitle, strings.deniedBody, [{ text: strings.notNow, style: 'cancel' }]);
  }
  return false;
}

export async function pickCameraPhoto(
  strings: CameraPermissionStrings = ENGLISH_CAMERA_STRINGS,
): Promise<PickedMedia | null> {
  if (!(await ensureCameraPermission(strings))) {
    return null;
  }
  const response = await imagePicker().launchCamera({
    mediaType: 'photo',
    maxWidth: MAX_IMAGE_EDGE,
    maxHeight: MAX_IMAGE_EDGE,
    quality: IMAGE_QUALITY,
    saveToPhotos: false,
    cameraType: 'back',
  });
  return handleImagePickerResponse(response, 'image/jpeg', strings);
}

export async function pickImage(): Promise<PickedMedia | null> {
  const response = await imagePicker().launchImageLibrary({
    mediaType: 'photo',
    selectionLimit: 1,
    maxWidth: MAX_IMAGE_EDGE,
    maxHeight: MAX_IMAGE_EDGE,
    quality: IMAGE_QUALITY,
    // iOS: hand back JPEG instead of HEIC so the API and browsers can read it.
    assetRepresentationMode: 'compatible',
  });
  return handleImagePickerResponse(response, 'image/jpeg');
}

export async function pickVideo(): Promise<PickedMedia | null> {
  const response = await imagePicker().launchImageLibrary({
    mediaType: 'video',
    selectionLimit: 1,
    // iOS: export as H.264 MP4 so the video plays on Android and web too.
    formatAsMp4: true,
  });
  return handleImagePickerResponse(response, 'video/mp4');
}

/** Same file kinds as the web picker's `accept` list. */
function documentTypes(): string[] {
  const { types } = documentPicker();
  const shared = [
    types.images,
    types.video,
    types.pdf,
    types.doc,
    types.docx,
    types.xls,
    types.xlsx,
    types.ppt,
    types.pptx,
    types.plainText,
    types.zip,
  ];
  // RAR has no system type identifier on iOS, so only Android can filter for it.
  return Platform.OS === 'android'
    ? [...shared, 'application/vnd.rar', 'application/x-rar-compressed']
    : shared;
}

export async function pickDocument(): Promise<PickedMedia | null> {
  return pickFromFiles(documentTypes());
}

/** A PDF from Files, for a business verification document (3-03). Photos use `pickImage`. */
export async function pickPdf(): Promise<PickedMedia | null> {
  return pickFromFiles([documentPicker().types.pdf]);
}

async function pickFromFiles(type: string[]): Promise<PickedMedia | null> {
  const picker = documentPicker();
  try {
    const [file] = await picker.pick({ type, mode: 'import' });
    const mimeType = file.type || 'application/octet-stream';
    const fileName = file.name || fallbackName('file', mimeType);

    // Copy into the app cache: Android content URIs and iOS import copies can
    // disappear before an upload (or retry) reads them.
    let uri = file.uri;
    try {
      const [copy] = await picker.keepLocalCopy({
        files: [{ uri: file.uri, fileName }],
        destination: 'cachesDirectory',
      });
      if (copy.status === 'success') {
        uri = copy.localUri;
      }
    } catch {
      // Keep the original URI; it is readable for the rest of this session.
    }

    return { uri, fileName, mimeType };
  } catch (error) {
    if (picker.isErrorWithCode(error) && error.code === picker.errorCodes.OPERATION_CANCELED) {
      return null;
    }
    Alert.alert('Could not open file', 'Please try again.');
    return null;
  }
}

/**
 * The value to put in a multipart upload for picked or recorded media.
 * React Native's FormData only sends a file part given `{ uri, name, type }`;
 * a Blob read with `fetch(uri).blob()` is not sent on iOS or Android.
 */
export async function toUploadFile(media: { uri: string; fileName: string; mimeType: string }): Promise<Blob> {
  return { uri: media.uri, name: media.fileName, type: media.mimeType } as unknown as Blob;
}
