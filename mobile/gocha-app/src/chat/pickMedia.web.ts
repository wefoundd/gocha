import type { PickedMedia } from './pickMedia';

function pickFile(accept: string, capture?: boolean): Promise<PickedMedia | null> {
  return new Promise((resolve) => {
    if (typeof document === 'undefined') {
      resolve(null);
      return;
    }

    const input = document.createElement('input');
    input.type = 'file';
    input.accept = accept;
    if (capture) {
      input.setAttribute('capture', 'environment');
    }

    input.onchange = () => {
      const file = input.files?.[0];
      if (!file) {
        resolve(null);
        return;
      }

      resolve({
        uri: URL.createObjectURL(file),
        fileName: file.name,
        mimeType: file.type || 'application/octet-stream',
      });
    };

    input.click();
  });
}

export const MEDIA_PICKING_SUPPORTED = true;

/** The browser asks for camera access itself; the strings are for the native twin. */
export async function pickCameraPhoto(_strings?: unknown): Promise<PickedMedia | null> {
  return pickFile('image/*', true);
}

export async function pickDocument(): Promise<PickedMedia | null> {
  return pickFile(
    'image/*,video/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.rar',
  );
}

export async function pickImage(): Promise<PickedMedia | null> {
  return pickFile('image/*');
}

export async function pickVideo(): Promise<PickedMedia | null> {
  return pickFile('video/mp4,video/quicktime,video/webm,video/*');
}

/** The browser Blob behind a picked or recorded `blob:` URL, for multipart uploads. */
export async function toUploadFile(media: { uri: string; fileName: string; mimeType: string }): Promise<Blob> {
  const response = await fetch(media.uri);
  return response.blob();
}

export type { PickedMedia };
