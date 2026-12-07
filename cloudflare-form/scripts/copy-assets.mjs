import { cp, mkdir, access } from "node:fs/promises";
import { resolve } from "node:path";

const source = resolve(process.cwd(), "../assets");
const target = resolve(process.cwd(), "public/assets");
const required = [
  "styles.css",
  "location-section.css",
  "fonts",
  "icons",
  "animations",
];

await access(source);
await mkdir(target, { recursive: true });
for (const item of required) {
  try {
    await cp(resolve(source, item), resolve(target, item), {
      recursive: true,
      force: true,
    });
  } catch (error) {
    if (error?.code !== "ENOENT") throw error;
  }
}
console.log("Reused Formphp F1 assets copied to cloudflare-form/public/assets");
