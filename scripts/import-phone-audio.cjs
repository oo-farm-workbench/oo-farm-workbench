const fs = require("node:fs");
const { spawnSync } = require("node:child_process");

const [path, callDate, container = "oo-farm-workbench-web-1"] = process.argv.slice(2);
if (!path || !/^20\d{2}-\d{2}-\d{2}$/.test(callDate ?? "")) {
  console.error("用法：node scripts/import-phone-audio.cjs 錄音路徑 YYYY-MM-DD [工作台容器名稱]");
  process.exit(2);
}

let file;
try {
  const info = fs.statSync(path);
  if (!info.isFile() || info.size <= 0 || info.size > 8388608) {
    throw new Error("請指定有內容且不超過 8 MB 的錄音檔。");
  }
  file = fs.openSync(path, "r");
  const result = spawnSync("docker", ["exec", "-i", container, "php", "/tools/import-phone-audio.php", callDate],
    { stdio: [file, "inherit", "inherit"], windowsHide: true });
  if (result.error) throw result.error;
  process.exitCode = result.status ?? 1;
} catch (error) {
  console.error("無法匯入錄音：" + error.message);
  process.exitCode = 1;
} finally {
  if (file !== undefined) fs.closeSync(file);
}
