const canvas = document.createElement("canvas");
const context = canvas.getContext("2d", {willReadFrequently:true});
const reader = new ZXing.Code128Reader();
function readBarcode(source, width, height) {
  const scale = Math.min(1, 1500 / Math.max(width, height));
  canvas.width = Math.max(1, Math.round(width * scale));
  canvas.height = Math.max(1, Math.round(height * scale));
  context.fillStyle = "white";
  context.fillRect(0, 0, canvas.width, canvas.height);
  context.drawImage(source, 0, 0, canvas.width, canvas.height);
  const luminance = new ZXing.HTMLCanvasElementLuminanceSource(canvas);
  const bitmap = new ZXing.BinaryBitmap(new ZXing.HybridBinarizer(luminance));
  return reader.decode(bitmap, new Map([[ZXing.DecodeHintType.TRY_HARDER, true]])).getText();
}
