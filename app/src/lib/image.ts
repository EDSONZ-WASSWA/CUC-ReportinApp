/**
 * Shrinks a photo for upload with the contextual API of expo-image-manipulator (SDK 58): resize to a
 * width, render, save as JPEG. The older one-call function is deprecated. Native only (the web picks files).
 */
export async function compressPhoto(uri: string, width: number, compress: number): Promise<{ uri: string }> {
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  const Manipulator = require('expo-image-manipulator') as typeof import('expo-image-manipulator');
  const context = Manipulator.ImageManipulator.manipulate(uri).resize({ width });
  const image = await context.renderAsync();
  return image.saveAsync({ compress, format: Manipulator.SaveFormat.JPEG });
}
