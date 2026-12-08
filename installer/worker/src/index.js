import { createBLAKE3 } from "hash-wasm";
const JSON_HEADERS = { "content-type": "application/json; charset=utf-8", "cache-control": "no-store" };
const COOKIE = "__Host-datadate_admin";
const encoder = new TextEncoder();

function json(data, status = 200, headers = {}) {
  return new Response(JSON.stringify(data), { status, headers: { ...JSON_HEADERS, ...headers } });
}
function fail(message, status = 400) { return json({ ok: false, error: message }, status); }
function randomToken(bytes = 32) {
  const value = crypto.getRandomValues(new Uint8Array(bytes));
  return btoa(String.fromCharCode(...value)).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/g, "");
}
async function sha256(value) {
  const digest = await crypto.subtle.digest("SHA-256", encoder.encode(value));
  return [...new Uint8Array(digest)].map(x => x.toString(16).padStart(2, "0")).join("");
}
async function passwordHash(password, salt = randomToken(16)) {
  const key = await crypto.subtle.importKey("raw", encoder.encode(password), "PBKDF2", false, ["deriveBits"]);
  const bits = await crypto.subtle.deriveBits({ name: "PBKDF2", salt: encoder.encode(salt), iterations: 310000, hash: "SHA-256" }, key, 256);
  const hash = btoa(String.fromCharCode(...new Uint8Array(bits)));
  return `pbkdf2_sha256$310000$${salt}$${hash}`;
}
async function verifyPassword(password, stored) {
  const [scheme, iterations, salt, expected] = (stored || "").split("$");
  if (scheme !== "pbkdf2_sha256" || !salt || !expected) return false;
  const key = await crypto.subtle.importKey("raw", encoder.encode(password), "PBKDF2", false, ["deriveBits"]);
  const bits = await crypto.subtle.deriveBits({ name: "PBKDF2", salt: encoder.encode(salt), iterations: Number(iterations), hash: "SHA-256" }, key, 256);
  const actual = btoa(String.fromCharCode(...new Uint8Array(bits)));
  if (actual.length !== expected.length) return false;
  let diff = 0;
  for (let i = 0; i < actual.length; i++) diff |= actual.charCodeAt(i) ^ expected.charCodeAt(i);
  return diff === 0;
}
async function encryptSecret(value, env) {
  if (!env.ENCRYPTION_KEY) throw new Error("ENCRYPTION_KEY is not configured");
  const raw = Uint8Array.from(atob(env.ENCRYPTION_KEY), c => c.charCodeAt(0));
  if (raw.length !== 32) throw new Error("ENCRYPTION_KEY must be a base64-encoded 32-byte key");
  const key = await crypto.subtle.importKey("raw", raw, "AES-GCM", false, ["encrypt"]);
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const cipher = await crypto.subtle.encrypt({ name: "AES-GCM", iv }, key, encoder.encode(value));
  return JSON.stringify({ v: 1, iv: btoa(String.fromCharCode(...iv)), data: btoa(String.fromCharCode(...new Uint8Array(cipher))) });
}
async function decryptSecret(payload, env) {
  const item = JSON.parse(payload);
  const raw = Uint8Array.from(atob(env.ENCRYPTION_KEY), c => c.charCodeAt(0));
  const key = await crypto.subtle.importKey("raw", raw, "AES-GCM", false, ["decrypt"]);
  const plain = await crypto.subtle.decrypt({ name: "AES-GCM", iv: Uint8Array.from(atob(item.iv), c => c.charCodeAt(0)) }, key, Uint8Array.from(atob(item.data), c => c.charCodeAt(0)));
  return new TextDecoder().decode(plain);
}
function cookieValue(request) {
  const pair = (request.headers.get("cookie") || "").split(";").map(x => x.trim()).find(x => x.startsWith(COOKIE + "="));
  return pair ? decodeURIComponent(pair.slice(COOKIE.length + 1)) : "";
}
function setCookie(token) {
  return `${COOKIE}=${encodeURIComponent(token)}; Path=/; HttpOnly; Secure; SameSite=Strict; Max-Age=43200`;
}
async function session(request, env) {
  const token = cookieValue(request);
  if (!token) return null;
  const hash = await sha256(token);
  const row = await env.DB.prepare("SELECT id, csrf_token, expires_at FROM admin_sessions WHERE token_hash = ?").bind(hash).first();
  if (!row || row.expires_at < Date.now()) return null;
  return row;
}
async function requireAdmin(request, env) {
  const current = await session(request, env);
  if (!current) return { response: fail("برای ادامه وارد پنل شو.", 401) };
  if (!["GET", "HEAD", "OPTIONS"].includes(request.method) && request.headers.get("x-csrf-token") !== current.csrf_token) {
    return { response: fail("درخواست معتبر نیست؛ صفحه را تازه‌سازی کن.", 403) };
  }
  return { current };
}
async function cloudflare(path, token, options = {}) {
  const response = await fetch("https://api.cloudflare.com/client/v4" + path, {
    ...options,
    headers: { authorization: `Bearer ${token}`, "content-type": "application/json", ...(options.headers || {}) }
  });
  const body = await response.json().catch(() => ({}));
  if (!response.ok || body.success === false) throw new Error(body.errors?.[0]?.message || `Cloudflare API error (${response.status})`);
  return body.result;
}
async function verifySupabaseProject(projectRef, accessToken) {
  if (!/^[a-z0-9]{20}$/.test(projectRef)) throw new Error('Project Ref سوپابیس معتبر نیست.');
  const response = await fetch('https://api.supabase.com/v1/projects/' + projectRef, { headers: { authorization: 'Bearer ' + accessToken } });
  const body = await response.json().catch(() => ({}));
  if (!response.ok) throw new Error(body.message || 'Supabase Access Token یا دسترسی پروژه معتبر نیست.');
  return { id: body.id, name: body.name, status: body.status, region: body.region };
}
async function applyPagesConfig(customer, token) {
  const plain = value => ({ type: "plain_text", value: String(value || "") });
  return cloudflare(`/accounts/${customer.account_id}/pages/projects/${customer.pages_project}`, token, {
    method: "PATCH",
    body: JSON.stringify({
      production_branch: "main",
      deployment_configs: {
        production: {
          env_vars: {
            APP_ENV: plain("production"),
            SUPABASE_URL: plain(customer.supabase_url),
            SUPABASE_PUBLISHABLE_KEY: plain(customer.publishable_key),
            PUBLIC_BOOKING_SLUG: plain(customer.booking_slug),
            TURNSTILE_SITE_KEY: plain(customer.turnstile_site_key)
          }
        }
      }
    })
  });
}

async function supabaseManagement(path, token, options = {}) {
  const response = await fetch("https://api.supabase.com" + path, {
    ...options,
    headers: { authorization: "Bearer " + token, ...(options.headers || {}) }
  });
  const raw = await response.text();
  let body = {};
  try { body = raw ? JSON.parse(raw) : {}; } catch { body = { message: raw.slice(0, 300) }; }
  if (!response.ok) {
    const message = body.message || body.error || body.msg || ("Supabase Management API (" + response.status + ")");
    throw new Error(message);
  }
  return body;
}

async function getSupabasePublishableKey(projectRef, token) {
  const keys = await supabaseManagement("/v1/projects/" + projectRef + "/api-keys?reveal=true", token).catch(() => []);
  const list = Array.isArray(keys) ? keys : [];
  const selected = list.find(x => String(x.api_key || "").startsWith("sb_publishable_") || x.type === "publishable") ||
    list.find(x => /anon|publishable/i.test(String(x.name || "")) && String(x.api_key || "").startsWith("eyJ"));
  return selected?.api_key || "";
}

function splitSqlStatements(sql) {
  const statements = [];
  let start = 0, i = 0, single = false, double = false, lineComment = false, blockDepth = 0, dollarTag = "";
  while (i < sql.length) {
    const ch = sql[i], next = sql[i + 1];
    if (lineComment) { if (ch === "\n") lineComment = false; i++; continue; }
    if (blockDepth > 0) {
      if (ch === "/" && next === "*") { blockDepth++; i += 2; continue; }
      if (ch === "*" && next === "/") { blockDepth--; i += 2; continue; }
      i++; continue;
    }
    if (dollarTag) {
      if (sql.startsWith(dollarTag, i)) { i += dollarTag.length; dollarTag = ""; continue; }
      i++; continue;
    }
    if (single) {
      if (ch === "'" && next === "'") { i += 2; continue; }
      if (ch === "'") single = false;
      i++; continue;
    }
    if (double) {
      if (ch === '"' && next === '"') { i += 2; continue; }
      if (ch === '"') double = false;
      i++; continue;
    }
    if (ch === "-" && next === "-") { lineComment = true; i += 2; continue; }
    if (ch === "/" && next === "*") { blockDepth = 1; i += 2; continue; }
    if (ch === "'") { single = true; i++; continue; }
    if (ch === '"') { double = true; i++; continue; }
    if (ch === "$") {
      const match = sql.slice(i).match(/^\$[A-Za-z_][A-Za-z0-9_]*\$|^\$\$/);
      if (match) { dollarTag = match[0]; i += dollarTag.length; continue; }
    }
    if (ch === ";") {
      const statement = sql.slice(start, i).trim();
      if (statement) statements.push(statement);
      start = i + 1;
    }
    i++;
  }
  if (single || double || blockDepth || dollarTag) throw new Error("فایل SQL ناقص یا دارای نقل‌قول بسته‌نشده است.");
  const tail = sql.slice(start).trim();
  if (tail) statements.push(tail);
  return statements;
}

function safeZipPath(path) {
  const normalized = String(path || "").replace(/\\/g, "/");
  if (!normalized || normalized.startsWith("/") || normalized.includes("\0")) return false;
  return normalized.split("/").every(part => part && part !== "." && part !== "..");
}

async function extractReleaseZip(buffer) {
  const bytes = new Uint8Array(buffer);
  const view = new DataView(buffer);
  const min = Math.max(0, bytes.length - 65557);
  let eocd = -1;
  for (let i = bytes.length - 22; i >= min; i--) {
    if (view.getUint32(i, true) === 0x06054b50) { eocd = i; break; }
  }
  if (eocd < 0) throw new Error("ساختار ZIP معتبر نیست (پایان فایل پیدا نشد).");
  const count = view.getUint16(eocd + 10, true);
  const centralOffset = view.getUint32(eocd + 16, true);
  if (count > 1200) throw new Error("تعداد فایل‌های ZIP بیش از حد مجاز است.");
  const files = new Map();
  let offset = centralOffset, total = 0;
  for (let i = 0; i < count; i++) {
    if (view.getUint32(offset, true) !== 0x02014b50) throw new Error("فهرست ZIP خراب است.");
    const method = view.getUint16(offset + 10, true);
    const compressedSize = view.getUint32(offset + 20, true);
    const uncompressedSize = view.getUint32(offset + 24, true);
    const nameLength = view.getUint16(offset + 28, true);
    const extraLength = view.getUint16(offset + 30, true);
    const commentLength = view.getUint16(offset + 32, true);
    const localOffset = view.getUint32(offset + 42, true);
    const name = new TextDecoder().decode(bytes.slice(offset + 46, offset + 46 + nameLength));
    offset += 46 + nameLength + extraLength + commentLength;
    if (name.endsWith("/")) continue;
    if (!safeZipPath(name)) throw new Error("مسیر ناامن داخل ZIP شناسایی شد.");
    if (uncompressedSize > 12 * 1024 * 1024) throw new Error("یک فایل داخل ZIP بیش از ۲۰ مگابایت است.");
    total += uncompressedSize;
    if (total > 35 * 1024 * 1024) throw new Error("حجم استخراج‌شده ZIP بیش از حد مجاز است.");
    if (view.getUint32(localOffset, true) !== 0x04034b50) throw new Error("ساختار فایل ZIP خراب است.");
    const localNameLength = view.getUint16(localOffset + 26, true);
    const localExtraLength = view.getUint16(localOffset + 28, true);
    const dataStart = localOffset + 30 + localNameLength + localExtraLength;
    const compressed = bytes.slice(dataStart, dataStart + compressedSize);
    let output;
    if (method === 0) output = compressed;
    else if (method === 8) {
      const stream = new Blob([compressed]).stream().pipeThrough(new DecompressionStream("deflate-raw"));
      output = new Uint8Array(await new Response(stream).arrayBuffer());
    } else throw new Error("روش فشرده‌سازی ZIP پشتیبانی نمی‌شود.");
    if (output.length !== uncompressedSize) throw new Error("حجم فایل استخراج‌شده با ZIP مطابقت ندارد.");
    files.set(name, output);
  }
  return files;
}

function bytesToBase64(bytes) {
  let binary = "";
  for (let i = 0; i < bytes.length; i += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(i, Math.min(i + 0x8000, bytes.length)));
  }
  return btoa(binary);
}

function contentTypeFor(path) {
  const ext = path.split(".").pop().toLowerCase();
  return ({ html:"text/html; charset=utf-8", css:"text/css; charset=utf-8", js:"text/javascript; charset=utf-8", mjs:"text/javascript; charset=utf-8", json:"application/json; charset=utf-8", svg:"image/svg+xml", png:"image/png", jpg:"image/jpeg", jpeg:"image/jpeg", webp:"image/webp", woff2:"font/woff2", woff:"font/woff", ico:"image/x-icon", txt:"text/plain; charset=utf-8", webmanifest:"application/manifest+json" })[ext] || "application/octet-stream";
}

async function cloudflarePagesRequest(path, token, options = {}) {
  const response = await fetch("https://api.cloudflare.com/client/v4" + path, {
    ...options,
    headers: { authorization: "Bearer " + token, ...(options.headers || {}) }
  });
  const body = await response.json().catch(() => ({}));
  if (!response.ok || body.success === false) throw new Error(body.errors?.[0]?.message || ("Cloudflare Pages API (" + response.status + ")"));
  return body.result;
}

async function deployPagesRelease(customer, token, release, env) {
  const object = await env.RELEASES.get(release.archive_key);
  if (!object) throw new Error("فایل بسته انتشار در R2 پیدا نشد.");
  const files = await extractReleaseZip(await object.arrayBuffer());
  const workerBundle = files.get("dist/_worker.js");
  const routesConfig = files.get("dist/functions-filepath-routing-config.json");
  if (!files.get("supabase/migrations/20261208100000_cloudflare_public_booking_hardening.sql") ||
      !files.get("supabase/functions/public-booking.zip") || !workerBundle || !files.has("dist/index.html")) {
    throw new Error("بسته انتشار ناقص است؛ dist/index.html، dist/_worker.js، فایل Migration و public-booking.zip الزامی‌اند.");
  }
  const assets = [];
  const assetHasher = await createBLAKE3();
  for (const [path, value] of files) {
    if (!path.startsWith("dist/")) continue;
    const relative = path.slice(5);
    if (!relative || relative === "_worker.js" || relative === "functions-filepath-routing-config.json" || relative.endsWith(".map")) continue;
    const fileName = relative.split("/").pop() || "";
    const dot = fileName.lastIndexOf(".");
    const extension = dot > 0 ? fileName.slice(dot + 1) : "";
    const hash = assetHasher.init().update(bytesToBase64(value)).update(extension).digest("hex").slice(0, 32);
    assets.push({ path: relative, hash, value });
  }
  if (!assets.some(x => x.path === "index.html")) throw new Error("فایل index.html در Build وجود ندارد.");
  const uploadTokenResult = await cloudflarePagesRequest("/accounts/" + customer.account_id + "/pages/projects/" + customer.pages_project + "/upload-token", token);
  const uploadToken = uploadTokenResult.jwt || uploadTokenResult.token;
  if (!uploadToken) throw new Error("Cloudflare توکن موقت آپلود Pages را برنگرداند.");
  const manifest = {};
  for (const asset of assets) manifest[asset.path] = asset.hash;
  const missingResponse = await fetch("https://api.cloudflare.com/client/v4/pages/assets/check-missing", {
    method: "POST",
    headers: { authorization: "Bearer " + uploadToken, "content-type": "application/json" },
    body: JSON.stringify({ hashes: assets.map(x => x.hash) })
  });
  const missingBody = await missingResponse.json().catch(() => ({}));
  if (!missingResponse.ok || missingBody.success === false) throw new Error(missingBody.errors?.[0]?.message || "بررسی Assetهای موجود در Pages ناموفق بود.");
  const missingHashes = Array.isArray(missingBody.result) ? missingBody.result : assets.map(x => x.hash);
  const missingSet = new Set(missingHashes);
  const toUpload = assets.filter(x => missingSet.has(x.hash));
  for (let i = 0; i < toUpload.length; i += 2) {
    const batch = toUpload.slice(i, i + 2).map(asset => ({
      key: asset.hash, value: bytesToBase64(asset.value), base64: true,
      metadata: { contentType: contentTypeFor(asset.path) }
    }));
    const response = await fetch("https://api.cloudflare.com/client/v4/pages/assets/upload", {
      method: "POST",
      headers: { authorization: "Bearer " + uploadToken, "content-type": "application/json" },
      body: JSON.stringify(batch)
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || result.success === false) throw new Error(result.errors?.[0]?.message || "آپلود Assetهای Pages ناموفق بود.");
  }
  const upsertResponse = await fetch("https://api.cloudflare.com/client/v4/pages/assets/upsert-hashes", {
    method: "POST",
    headers: { authorization: "Bearer " + uploadToken, "content-type": "application/json" },
    body: JSON.stringify({ hashes: assets.map(x => x.hash) })
  });
  const upsertBody = await upsertResponse.json().catch(() => ({}));
  if (!upsertResponse.ok || upsertBody.success === false) throw new Error(upsertBody.errors?.[0]?.message || "ثبت Hashهای Asset در Pages ناموفق بود.");
  const form = new FormData();
  form.set("manifest", JSON.stringify(manifest));
  form.set("branch", "main");
  form.set("commit_dirty", "false");
  form.set("commit_message", "DataDate release " + release.version);
  form.set("pages_build_output_dir", "dist");
  form.set("_worker.js", new Blob([workerBundle], { type: "application/javascript" }), "_worker.js");
  if (routesConfig) form.set("functions-filepath-routing-config.json", new Blob([routesConfig], { type: "application/json" }), "functions-filepath-routing-config.json");
  const response = await fetch("https://api.cloudflare.com/client/v4/accounts/" + customer.account_id + "/pages/projects/" + customer.pages_project + "/deployments", {
    method: "POST", headers: { authorization: "Bearer " + token }, body: form
  });
  const body = await response.json().catch(() => ({}));
  if (!response.ok || body.success === false) throw new Error(body.errors?.[0]?.message || ("Pages deployment (" + response.status + ")"));
  const stablePagesUrl = customer.pages_url || ("https://" + customer.pages_project + ".pages.dev");
  return { deployment_id: body.result?.id || "", url: stablePagesUrl, deployment_url: body.result?.url || "" };
}

async function waitForPagesDeployment(customer, token, deploymentId) {
  if (!deploymentId) throw new Error("Cloudflare شناسه Deployment را برنگرداند.");
  for (let attempt = 0; attempt < 30; attempt++) {
    const deployment = await cloudflarePagesRequest(
      "/accounts/" + customer.account_id + "/pages/projects/" + customer.pages_project + "/deployments/" + deploymentId,
      token
    );
    const status = deployment.latest_stage?.status;
    if (status === "success") return deployment;
    if (status === "failure" || status === "canceled") {
      throw new Error("Cloudflare Pages Deployment با وضعیت " + status + " متوقف شد.");
    }
    await new Promise(resolve => setTimeout(resolve, 2000));
  }
  throw new Error("مهلت انتظار برای تکمیل Deploy فرم تمام شد؛ وضعیت Deployment را در Cloudflare بررسی کن.");
}

async function deployPublicBookingFunction(projectRef, token, zipBytes) {
  const form = new FormData();
  form.set("file", new Blob([zipBytes], { type: "application/zip" }), "public-booking.zip");
  form.set("metadata", JSON.stringify({ name: "public-booking", entrypoint_path: "index.ts", verify_jwt: false }));
  return supabaseManagement("/v1/projects/" + projectRef + "/functions/deploy?slug=public-booking", token, {
    method: "POST", body: form
  });
}

async function runInstall(customer, version, env, id) {
  const steps = [];
  const now = Date.now();
  const lock = await env.DB.prepare("UPDATE customers SET status='installing', install_error='', install_updated_at=?, updated_at=? WHERE id=? AND (status!='installing' OR install_updated_at IS NULL OR install_updated_at<?)")
    .bind(now, now, id, now - 15 * 60 * 1000).run();
  if (Number(lock.meta?.changes || 0) === 0) throw new Error("نصب این مشتری همین حالا در حال اجراست؛ چند دقیقه صبر کن.");
  const save = async (name, status, message = "") => {
    const existing = steps.findIndex(x => x.name === name);
    const item = { name, status, message, at: Date.now() };
    if (existing >= 0) steps[existing] = item; else steps.push(item);
    await env.DB.prepare("UPDATE customers SET install_steps_json=?, install_error=?, install_updated_at=?, updated_at=? WHERE id=?")
      .bind(JSON.stringify(steps), status === "error" ? message : "", Date.now(), Date.now(), id).run();
  };
  const release = await env.DB.prepare("SELECT * FROM releases WHERE version=?").bind(version).first();
  if (!release || !release.archive_key) throw new Error("نسخه انتشار معتبر یا فایل ZIP آن پیدا نشد.");
  const cfToken = await decryptSecret(customer.cloudflare_token_enc, env);
  const sbToken = await decryptSecret(customer.supabase_access_token_enc, env);
  let turnstileSecret = "";
  const ref = customer.project_ref;
  if (!ref) throw new Error("شناسه پروژه Supabase ثبت نشده است.");
  try {
    await save("supabase", "running", "بررسی دسترسی Supabase");
    const project = await verifySupabaseProject(ref, sbToken);
    if (project.status !== "ACTIVE_HEALTHY") throw new Error("پروژه Supabase هنوز ACTIVE_HEALTHY نیست: " + project.status);
    await save("supabase", "done", "پروژه " + (project.name || ref) + " آماده است");

    await save("turnstile", "running", "ساخت یا بررسی Turnstile Widget");
    turnstileSecret = await ensureTurnstileWidget(customer, cfToken, env, id);
    await verifyTurnstileSecret(turnstileSecret);
    await save("turnstile", "done", "Widget ساخته و Secret Key توسط Cloudflare تأیید شد");

    await save("pages", "running", "ساخت یا بررسی Pages project");
    if (!customer.pages_project) {
      const projects = await cloudflare("/accounts/" + customer.account_id + "/pages/projects?per_page=50", cfToken);
      let project = (projects || []).find(x => x.name === customer.slug);
      if (project) {
        project = await cloudflare("/accounts/" + customer.account_id + "/pages/projects/" + customer.slug, cfToken);
      }
      if (project?.source?.type && project.source.type !== "direct_upload") {
        throw new Error("Pages project موجود به GitHub/GitLab متصل است و قابل تبدیل به Direct Upload نیست؛ نام پروژه جدیدی انتخاب کن.");
      }
      const existingMessage = project?.latest_deployment?.deployment_trigger?.metadata?.commit_message || "";
      if (project?.latest_deployment && !String(existingMessage).startsWith("DataDate release ")) {
        throw new Error("یک Pages project با همین نام و Deployment غیرمرتبط پیدا شد؛ برای جلوگیری از بازنویسی آن، Slug دیگری انتخاب کن.");
      }
      if (!project) {
        project = await cloudflare("/accounts/" + customer.account_id + "/pages/projects", cfToken, {
          method: "POST", body: JSON.stringify({ name: customer.slug, production_branch: "main" })
        });
      }
      const pagesUrl = project.subdomain ? "https://" + project.subdomain : "https://" + customer.slug + ".pages.dev";
      await env.DB.prepare("UPDATE customers SET pages_project=?, pages_url=?, updated_at=? WHERE id=?")
        .bind(customer.slug, pagesUrl, Date.now(), id).run();
      customer.pages_project = customer.slug;
      customer.pages_url = pagesUrl;
    }
    await applyPagesConfig(customer, cfToken);
    await save("pages", "done", "پروژه Pages ساخته و متغیرهای عمومی تنظیم شد");

    await save("database", "running", "اعمال Migration رزرو عمومی");
    const releaseObject = await env.RELEASES.get(release.archive_key);
    if (!releaseObject) throw new Error("فایل انتشار در R2 پیدا نشد.");
    const packageFiles = await extractReleaseZip(await releaseObject.arrayBuffer());
    const migration = packageFiles.get("supabase/migrations/20261208100000_cloudflare_public_booking_hardening.sql");
    const functionZip = packageFiles.get("supabase/functions/public-booking.zip");
    if (!migration || !functionZip) throw new Error("فایل‌های Supabase در بسته انتشار ناقص‌اند.");
    const migrationSql = new TextDecoder().decode(migration);
    const statements = splitSqlStatements(migrationSql);
    try {
      for (let index = 0; index < statements.length; index++) {
        await supabaseManagement("/v1/projects/" + ref + "/database/query", sbToken, {
          method: "POST",
          headers: { "content-type": "application/json" },
          body: JSON.stringify({ query: statements[index], read_only: false })
        });
        if ((index + 1) % 5 === 0 || index === statements.length - 1) {
          await save("database", "running", "اجرای Migration: " + (index + 1) + " از " + statements.length);
        }
      }
    } catch (queryError) {
      try {
        await supabaseManagement("/v1/projects/" + ref + "/database/migrations", sbToken, {
          method: "POST",
          headers: { "content-type": "application/json" },
          body: JSON.stringify({ name: "cloudflare_public_booking_hardening", query: migrationSql })
        });
      } catch (migrationError) {
        throw new Error("اجرای Migration در Supabase ناموفق بود. Query API: " + queryError.message + " · Migration API: " + migrationError.message);
      }
    }
    await save("database", "done", "Migration با موفقیت اعمال شد");

    await save("secret", "running", "ثبت Turnstile Secret در Supabase");
    await supabaseManagement("/v1/projects/" + ref + "/secrets", sbToken, {
      method: "POST",
      headers: { "content-type": "application/json" },
      body: JSON.stringify([{ name: "TURNSTILE_SECRET_KEY", value: turnstileSecret }])
    });
    await save("secret", "done", "Secret فقط در Supabase ذخیره شد");

    await save("function", "running", "انتشار Edge Function رزرو");
    await deployPublicBookingFunction(ref, sbToken, functionZip);
    await save("function", "done", "تابع public-booking منتشر شد");

    await save("deploy", "running", "انتشار فرم روی Cloudflare Pages");
    const deployed = await deployPagesRelease(customer, cfToken, release, env);
    await env.DB.prepare("UPDATE customers SET pages_deployment_id=?, pages_url=?, current_version=?, updated_at=? WHERE id=?")
      .bind(deployed.deployment_id, deployed.url || customer.pages_url, version, Date.now(), id).run();
    await save("deploy", "running", "در انتظار آماده‌شدن Deployment در Cloudflare");
    await waitForPagesDeployment(customer, cfToken, deployed.deployment_id);
    await save("deploy", "done", "نسخه فرم روی Pages منتشر و آماده شد");

    await save("domain", "running", "اتصال زیردامنه مرکزی");
    await ensureTenantDns(customer.domain, env);
    await save("domain", "done", "رکورد CNAME به Worker مرکزی متصل شد");

    await save("test", "running", "تست اتصال زنده فرم و Supabase");
    const pagesBase = (deployed.url || customer.pages_url || "").replace(/\/$/, "");
    const domainBase = "https://" + customer.domain;
    const configResponse = await fetch(pagesBase + "/api/config", { headers: { accept: "application/json" } });
    const config = await configResponse.json().catch(() => ({}));
    if (!configResponse.ok || config.configured !== true) throw new Error("تنظیمات عمومی فرم آماده نیست: " + (config.error || configResponse.status));
    const catalogResponse = await fetch(domainBase + "/api/catalog", { headers: { accept: "application/json" } });
    const catalog = await catalogResponse.json().catch(() => ({}));
    if (!catalogResponse.ok || !catalog.business || !Array.isArray(catalog.services)) {
      throw new Error("اتصال به Catalog سوپابیس موفق نشد: " + (catalog.error || catalogResponse.status));
    }
    let domainConfigResponse = null, domainConfig = {};
    for (let attempt = 0; attempt < 6; attempt++) {
      try {
        domainConfigResponse = await fetch(domainBase + "/api/config", { headers: { accept: "application/json" } });
        domainConfig = await domainConfigResponse.json().catch(() => ({}));
        if (domainConfigResponse.ok && domainConfig.configured === true) break;
      } catch {}
      if (attempt < 5) await new Promise(resolve => setTimeout(resolve, 1500));
    }
    if (!domainConfigResponse?.ok || domainConfig.configured !== true) throw new Error("دامنه اختصاصی پس از چند تلاش به Worker مرکزی متصل نشد.");
    await save("test", "done", "Catalog دریافت شد؛ " + catalog.services.length + " خدمت پیدا شد و دامنه اختصاصی پاسخ می‌دهد");
    await env.DB.prepare("UPDATE customers SET status='connected', last_checked_at=?, install_error='', updated_at=? WHERE id=?")
      .bind(Date.now(), Date.now(), id).run();
    return { ok: true, status: "connected", version, url: domainBase, steps };
  } catch (error) {
    await save("install", "error", error.message || "خطای نصب");
    await env.DB.prepare("UPDATE customers SET status='attention', updated_at=? WHERE id=?").bind(Date.now(), id).run();
    throw error;
  }
}


async function ensureTenantDns(domain, env) {
  const zoneId = String(env.PRIMARY_ZONE_ID || "").trim();
  const zoneToken = String(env.PRIMARY_ZONE_TOKEN || "").trim();
  const primaryDomain = String(env.PRIMARY_DOMAIN || "datadate.ir").toLowerCase();
  if (!zoneId || !zoneToken) throw new Error("توکن DNS مرکزی تنظیم نشده است؛ PRIMARY_ZONE_ID و PRIMARY_ZONE_TOKEN را روی Worker تنظیم کن.");
  if (!domain.endsWith("." + primaryDomain) || domain === "install." + primaryDomain) {
    throw new Error("زیردامنه باید زیر دامنه اصلی " + primaryDomain + " باشد.");
  }
  const target = "install." + primaryDomain;
  const records = await cloudflare("/zones/" + zoneId + "/dns_records?name=" + encodeURIComponent(domain) + "&per_page=100", zoneToken);
  const existing = (records || []).find(x => x.name === domain);
  const payload = { type: "CNAME", name: domain, content: target, proxied: true, ttl: 1 };
  if (existing && existing.type !== "CNAME") throw new Error("برای این زیردامنه رکورد DNS از نوع " + existing.type + " وجود دارد؛ ابتدا آن را در Zone مرکزی بررسی کن.");
  if (existing && existing.content !== target) throw new Error("این زیردامنه قبلاً به مقصد دیگری اشاره می‌کند؛ برای جلوگیری از قطع سرویس آن را خودکار تغییر ندادم.");

  const pattern = domain + "/*";
  const routes = await cloudflare("/zones/" + zoneId + "/workers/routes", zoneToken);
  const route = (routes || []).find(x => x.pattern === pattern);
  if (route && route.script && route.script !== "datadate-installer") {
    throw new Error("برای این دامنه Worker Route دیگری فعال است؛ آن را بررسی کن و سپس نصب را دوباره اجرا کن.");
  }
  if (route) {
    await cloudflare("/zones/" + zoneId + "/workers/routes/" + route.id, zoneToken, {
      method: "PUT", body: JSON.stringify({ pattern, script: "datadate-installer" })
    });
  } else {
    await cloudflare("/zones/" + zoneId + "/workers/routes", zoneToken, {
      method: "POST", body: JSON.stringify({ pattern, script: "datadate-installer" })
    });
  }
  if (existing) await cloudflare("/zones/" + zoneId + "/dns_records/" + existing.id, zoneToken, { method: "PUT", body: JSON.stringify(payload) });
  else await cloudflare("/zones/" + zoneId + "/dns_records", zoneToken, { method: "POST", body: JSON.stringify(payload) });
  return true;
}

async function proxyTenantDomain(request, env, host) {
  const primaryDomain = String(env.PRIMARY_DOMAIN || "datadate.ir").toLowerCase();
  if (!host.endsWith("." + primaryDomain) || host === "install." + primaryDomain) return null;
  const customer = await env.DB.prepare("SELECT pages_url FROM customers WHERE lower(domain)=? AND status IN ('connected','installing','attention','project_created','pending')").bind(host.toLowerCase()).first();
  if (!customer?.pages_url) return new Response("دامنه در مرکز مدیریت DataDate ثبت نشده است.", { status: 404 });
  const target = new URL(customer.pages_url);
  const upstreamUrl = new URL(request.url);
  upstreamUrl.protocol = "https:";
  upstreamUrl.hostname = target.hostname;
  upstreamUrl.port = "";
  const forwarded = new Request(request);
  if (forwarded.headers.has("origin")) {
    let incomingOrigin;
    try { incomingOrigin = new URL(forwarded.headers.get("origin")); }
    catch { return new Response("Origin نامعتبر است.", { status: 403 }); }
    if (incomingOrigin.protocol !== "https:" || incomingOrigin.host.toLowerCase() !== host.toLowerCase()) {
      return new Response("درخواست بین‌دامنه‌ای مجاز نیست.", { status: 403 });
    }
    forwarded.headers.set("origin", target.origin);
  }
  forwarded.headers.delete("host");
  const upstreamRequest = new Request(upstreamUrl.toString(), forwarded);
  const upstream = await fetch(upstreamRequest);
  const responseHeaders = new Headers(upstream.headers);
  const location = responseHeaders.get("location");
  if (location) {
    try {
      const redirectUrl = new URL(location, target.origin);
      if (redirectUrl.hostname === target.hostname) {
        redirectUrl.hostname = host;
        responseHeaders.set("location", redirectUrl.toString());
      }
    } catch {}
  }
  responseHeaders.set("x-content-type-options", "nosniff");
  responseHeaders.set("referrer-policy", "strict-origin-when-cross-origin");
  return new Response(upstream.body, { status: upstream.status, statusText: upstream.statusText, headers: responseHeaders });
}

async function verifyTurnstileSecret(secret) {
  const body = new URLSearchParams({ secret, response: "datadate-installer-invalid-probe-token" });
  const response = await fetch("https://challenges.cloudflare.com/turnstile/v0/siteverify", {
    method: "POST",
    headers: { "content-type": "application/x-www-form-urlencoded" },
    body
  });
  const result = await response.json().catch(() => ({}));
  if (!response.ok || (result["error-codes"] || []).includes("invalid-input-secret")) {
    throw new Error("Turnstile Secret Key معتبر نیست یا Cloudflare آن را نپذیرفت.");
  }
  return true;
}

async function ensureTurnstileWidget(customer, cloudflareToken, env, id) {
  if (customer.turnstile_site_key && customer.turnstile_secret_enc) {
    return await decryptSecret(customer.turnstile_secret_enc, env);
  }
  const widget = await cloudflare("/accounts/" + customer.account_id + "/challenges/widgets", cloudflareToken, {
    method: "POST",
    body: JSON.stringify({
      domains: [customer.domain],
      mode: "managed",
      name: "DataDate Booking - " + customer.name
    })
  });
  if (!widget?.sitekey || !widget?.secret) throw new Error("Cloudflare Turnstile Widget ساخته شد اما کلیدها برنگشتند.");
  const encryptedSecret = await encryptSecret(widget.secret, env);
  await env.DB.prepare("UPDATE customers SET turnstile_site_key=?, turnstile_secret_enc=?, updated_at=? WHERE id=?")
    .bind(widget.sitekey, encryptedSecret, Date.now(), id).run();
  customer.turnstile_site_key = widget.sitekey;
  customer.turnstile_secret_enc = encryptedSecret;
  return widget.secret;
}

async function loginRateLimit(request, env) {
  const ipHash = await sha256(request.headers.get("CF-Connecting-IP") || "unknown-client");
  const now = Date.now();
  await env.DB.prepare("DELETE FROM login_attempts WHERE attempted_at < ?").bind(now - 86400000).run();
  const row = await env.DB.prepare("SELECT COUNT(*) AS total FROM login_attempts WHERE ip_hash=? AND attempted_at>?")
    .bind(ipHash, now - 900000).first();
  return { ipHash, blocked: Number(row?.total || 0) >= 8 };
}
async function createSession(env) {
  const token = randomToken();
  const csrf = randomToken(24);
  await env.DB.prepare("INSERT INTO admin_sessions (token_hash, csrf_token, expires_at, created_at) VALUES (?, ?, ?, ?)")
    .bind(await sha256(token), csrf, Date.now() + 43200000, Date.now()).run();
  return { token, csrf };
}
async function handleApi(request, env, url) {
  const path = url.pathname;
  if (request.method === "GET" && path === "/api/health") return json({ ok: true, service: "datadate-installer", version: "0.1.0" });
  if (request.method === "GET" && path === "/api/setup/status") {
    const row = await env.DB.prepare("SELECT value FROM settings WHERE key='admin_password_hash'").first();
    return json({ setup_required: !row });
  }
  if (request.method === "POST" && path === "/api/setup") {
    const existing = await env.DB.prepare("SELECT value FROM settings WHERE key='admin_password_hash'").first();
    if (existing) return fail("راه‌اندازی اولیه قبلاً انجام شده است.", 409);
    const body = await request.json();
    if (!env.SETUP_KEY || body.setup_key !== env.SETUP_KEY) return fail("کلید راه‌اندازی اولیه معتبر نیست.", 403);
    if (typeof body.password !== "string" || body.password.length < 14) return fail("رمز اصلی باید حداقل ۱۴ کاراکتر باشد.");
    await env.DB.prepare("INSERT INTO settings (key, value) VALUES ('admin_password_hash', ?)").bind(await passwordHash(body.password)).run();
    const created = await createSession(env);
    return json({ ok: true, csrf: created.csrf }, 200, { "set-cookie": setCookie(created.token) });
  }
  if (request.method === "POST" && path === "/api/login") {
    const limit = await loginRateLimit(request, env);
    if (limit.blocked) return fail("تعداد تلاش‌های ورود زیاد است. ۱۵ دقیقه دیگر دوباره امتحان کن.", 429);
    const body = await request.json();
    const stored = await env.DB.prepare("SELECT value FROM settings WHERE key='admin_password_hash'").first();
    if (!stored || !(await verifyPassword(String(body.password || ""), stored.value))) {
      await env.DB.prepare("INSERT INTO login_attempts (ip_hash, attempted_at) VALUES (?, ?)").bind(limit.ipHash, Date.now()).run();
      return fail("رمز عبور درست نیست.", 401);
    }
    await env.DB.prepare("DELETE FROM login_attempts WHERE ip_hash=?").bind(limit.ipHash).run();
    const created = await createSession(env);
    return json({ ok: true, csrf: created.csrf }, 200, { "set-cookie": setCookie(created.token) });
  }
  if (request.method === "POST" && path === "/api/logout") {
    const current = await session(request, env);
    if (current) await env.DB.prepare("DELETE FROM admin_sessions WHERE id=?").bind(current.id).run();
    return json({ ok: true }, 200, { "set-cookie": `${COOKIE}=; Path=/; HttpOnly; Secure; SameSite=Strict; Max-Age=0` });
  }
  const auth = await requireAdmin(request, env);
  if (auth.response) return auth.response;
  if (request.method === "GET" && path === "/api/me") return json({ ok: true, csrf: auth.current.csrf_token });
  if (request.method === "POST" && path === "/api/supabase/verify") {
    const body = await request.json();
    const parsed = new URL(String(body.supabase_url || ""));
    const projectRef = parsed.hostname.match(/^([a-z0-9]{20})\.supabase\.co$/)?.[1];
    if (!projectRef || typeof body.supabase_access_token !== "string" || !body.supabase_access_token.trim()) return fail("آدرس پروژه و Supabase Access Token الزامی است.");
    const project = await verifySupabaseProject(projectRef, body.supabase_access_token.trim());
    const publishableKey = await getSupabasePublishableKey(projectRef, body.supabase_access_token.trim());
    return json({ ok: true, project_ref: projectRef, project, publishable_key: publishableKey });
  }
  if (request.method === "POST" && path === "/api/cloudflare/verify") {
    const body = await request.json();
    if (!body.token || typeof body.token !== "string") return fail("Cloudflare API Token الزامی است.");
    const verified = await cloudflare("/user/tokens/verify", body.token);
    if (verified.status !== "active") return fail("این API Token فعال نیست.", 422);
    const accounts = await cloudflare("/accounts?per_page=50", body.token);
    return json({ ok: true, status: verified.status, accounts: (accounts || []).map(a => ({ id: a.id, name: a.name })) });
  }
  if (request.method === "GET" && path === "/api/customers") {
    const result = await env.DB.prepare("SELECT id, name, slug, domain, account_id, account_name, pages_project, pages_url, supabase_url, booking_slug, current_version, status, last_checked_at, notes, install_steps_json, install_error, install_updated_at, created_at, updated_at FROM customers ORDER BY created_at DESC").all();
    return json({ ok: true, customers: result.results || [] });
  }
  if (request.method === "POST" && path === "/api/customers") {
    const b = await request.json();
    const required = ["name", "slug", "account_id", "cloudflare_token", "supabase_url", "booking_slug", "supabase_access_token"];
    for (const field of required) if (typeof b[field] !== "string" || !b[field].trim()) return fail(`فیلد ${field} الزامی است.`);
    if (!/^[a-z0-9][a-z0-9-]{1,48}$/.test(b.slug)) return fail("شناسه مشتری فقط حروف کوچک انگلیسی، عدد و خط تیره باشد.");
    const primaryDomain = String(env.PRIMARY_DOMAIN || "datadate.ir").toLowerCase();
    const requestedDomain = String(b.domain || (b.slug + "." + primaryDomain)).trim().toLowerCase().replace(/^https?:\/\//, "").replace(/\/$/, "");
    const domainPrefix = requestedDomain.slice(0, -(primaryDomain.length + 1));
    if (!requestedDomain.endsWith("." + primaryDomain) || requestedDomain.split(".").length !== primaryDomain.split(".").length + 1 || requestedDomain === "install." + primaryDomain || !/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/.test(domainPrefix)) return fail("دامنه باید یک زیردامنه مستقیم مثل ali." + primaryDomain + " باشد.");
    if (!/^https:\/\/[a-z0-9-]+\.supabase\.co$/.test(b.supabase_url)) return fail("آدرس Supabase معتبر نیست.");
    if (!/^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$/i.test(b.booking_slug)) return fail("Booking Slug باید ۳ تا ۶۴ کاراکتر و فقط شامل حروف، عدد و خط تیره باشد.");
    const verified = await cloudflare("/user/tokens/verify", b.cloudflare_token);
    if (verified.status !== "active") return fail("Cloudflare API Token فعال نیست.", 422);
    const accounts = await cloudflare("/accounts?per_page=50", b.cloudflare_token);
    const account = (accounts || []).find(a => a.id === b.account_id);
    if (!account) return fail("این Token به Account ID انتخاب‌شده دسترسی ندارد.", 403);
    const parsedSupabase = new URL(b.supabase_url);
    const projectRef = parsedSupabase.hostname.match(/^([a-z0-9]{20})\.supabase\.co$/)?.[1];
    if (!projectRef) return fail('آدرس Supabase معتبر نیست.');
    await verifySupabaseProject(projectRef, b.supabase_access_token.trim());
    const publishableKey = String(b.publishable_key || "").trim() || await getSupabasePublishableKey(projectRef, b.supabase_access_token.trim());
    if (!publishableKey) return fail("Publishable Key از Supabase دریافت نشد؛ مجوز Secrets Read را به PAT بده یا کلید عمومی را دستی وارد کن.");
    if (!publishableKey.startsWith("sb_publishable_") && !publishableKey.startsWith("eyJ")) return fail("Publishable Key معتبر نیست.");
    const encrypted = await encryptSecret(b.cloudflare_token, env);
    const supabaseTokenEncrypted = await encryptSecret(b.supabase_access_token.trim(), env);
    const turnstileSecretEncrypted = b.turnstile_secret_key?.trim() ? await encryptSecret(b.turnstile_secret_key.trim(), env) : "";
    const id = crypto.randomUUID();
    await env.DB.prepare(`INSERT INTO customers
      (id,name,slug,domain,account_id,account_name,cloudflare_token_enc,supabase_url,publishable_key,booking_slug,turnstile_site_key,supabase_access_token_enc,turnstile_secret_enc,project_ref,pages_project,pages_url,current_version,status,notes,created_at,updated_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)`)
      .bind(id,b.name.trim(),b.slug.trim(),requestedDomain,b.account_id,account.name,encrypted,b.supabase_url,publishableKey,b.booking_slug,String(b.turnstile_site_key || ""),supabaseTokenEncrypted,turnstileSecretEncrypted,projectRef,"","", "", "pending",(b.notes||"").trim(),Date.now(),Date.now()).run();
    return json({ ok: true, id });
  }
  const customerMatch = path.match(/^\/api\/customers\/([0-9a-f-]+)(?:\/(check|create-pages|configure-pages|install|notes))?$/i);
  if (customerMatch) {
    const [, id, action] = customerMatch;
    const customer = await env.DB.prepare("SELECT * FROM customers WHERE id=?").bind(id).first();
    if (!customer) return fail("مشتری پیدا نشد.", 404);
    if (request.method === "POST" && action === "install") {
      const body = await request.json().catch(() => ({}));
      if (typeof body.version !== "string" || !/^\d+\.\d+\.\d+$/.test(body.version)) return fail("نسخه انتشار را انتخاب کن.");
      try {
        const result = await runInstall(customer, body.version, env, id);
        return json(result);
      } catch (error) {
        const message = error.message || "نصب خودکار کامل نشد.";
        if (!message.includes("همین حالا در حال اجراست")) {
          await env.DB.prepare("UPDATE customers SET status='attention', install_error=?, install_updated_at=?, updated_at=? WHERE id=?")
            .bind(message, Date.now(), Date.now(), id).run();
        }
        return fail(message, 502);
      }
    }
    if (request.method === "PATCH" && action === "notes") {
      const b = await request.json();
      await env.DB.prepare("UPDATE customers SET notes=?, updated_at=? WHERE id=?").bind(String(b.notes||"").slice(0,4000),Date.now(),id).run();
      return json({ ok: true });
    }
    const token = await decryptSecret(customer.cloudflare_token_enc, env);
    if (request.method === "POST" && action === "create-pages") {
      if (customer.pages_project) return fail("برای این مشتری Pages project ثبت شده است.", 409);
      const projectName = customer.slug;
      const created = await cloudflare(`/accounts/${customer.account_id}/pages/projects`, token, {
        method: "POST", body: JSON.stringify({ name: projectName, production_branch: "main" })
      });
      const pagesUrl = created.subdomain ? `https://${created.subdomain}` : `https://${projectName}.pages.dev`;
      await env.DB.prepare("UPDATE customers SET pages_project=?, pages_url=?, status='project_created', updated_at=? WHERE id=?")
        .bind(projectName,pagesUrl,Date.now(),id).run();
      try {
        await applyPagesConfig({ ...customer, pages_project: projectName }, token);
        return json({ ok: true, configured: true, project: projectName, url: pagesUrl, note: "پروژه ساخته و متغیرهای عمومی اتصال تنظیم شدند." });
      } catch (e) {
        await env.DB.prepare("UPDATE customers SET status='attention', updated_at=? WHERE id=?").bind(Date.now(),id).run();
        return json({ ok: true, configured: false, project: projectName, url: pagesUrl, warning: e.message });
      }
    }
    if (request.method === "POST" && action === "configure-pages") {
      await applyPagesConfig(customer, token);
      await env.DB.prepare("UPDATE customers SET status='project_created', updated_at=? WHERE id=?").bind(Date.now(),id).run();
      return json({ ok: true, configured: true });
    }
    if (request.method === "POST" && action === "check") {
      let cfStatus = "unknown", pagesUrl = customer.pages_url, latest = null, cfError = null;
      try {
        const projects = await cloudflare(`/accounts/${customer.account_id}/pages/projects`, token);
        const project = (projects || []).find(p => p.name === customer.pages_project);
        cfStatus = project ? "connected" : "project_missing";
        if (project) {
          latest = project.latest_deployment?.latest_stage?.status || project.latest_deployment?.environment || null;
          pagesUrl = project.subdomain ? `https://${project.subdomain}` : pagesUrl;
        }
      } catch (e) { cfStatus = "error"; cfError = e.message; }
      let formStatus = "not_configured";
      if (pagesUrl && customer.pages_project) {
        try {
          const r = await fetch(pagesUrl.replace(/\/$/,"") + "/api/catalog", { headers: { accept: "application/json" } });
          const body = await r.json().catch(() => ({}));
          formStatus = r.ok && body.business && Array.isArray(body.services) ? "reachable" : "unreachable";
        } catch { formStatus = "unreachable"; }
      }
      let domainStatus = "not_configured";
      if (customer.domain) {
        try {
          const r = await fetch("https://" + customer.domain + "/api/catalog", { headers: { accept: "application/json" } });
          const body = await r.json().catch(() => ({}));
          domainStatus = r.ok && body.business && Array.isArray(body.services) ? "reachable" : "unreachable";
        } catch { domainStatus = "unreachable"; }
      }
      const status = cfStatus === "connected" && formStatus === "reachable" && domainStatus === "reachable" ? "connected" : cfStatus === "error" ? "error" : "attention";
      await env.DB.prepare("UPDATE customers SET status=?, pages_url=?, last_checked_at=?, updated_at=? WHERE id=?")
        .bind(status,pagesUrl,Date.now(),Date.now(),id).run();
      return json({ ok: true, status, cloudflare: cfStatus, form: formStatus, domain: domainStatus, latest_deployment: latest, error: cfError });
    }
  }
  if (request.method === "GET" && path === "/api/releases") {
    const result = await env.DB.prepare("SELECT version, title, changelog, compatibility, archive_name, archive_size, created_at FROM releases ORDER BY created_at DESC").all();
    return json({ ok: true, releases: result.results || [] });
  }
  if (request.method === "POST" && path === "/api/releases/upload") {
    if (!env.RELEASES) return fail("مخزن R2 برای فایل نسخه تنظیم نشده است.", 503);
    const form = await request.formData();
    const version = String(form.get("version") || "");
    const title = String(form.get("title") || "");
    const changelog = String(form.get("changelog") || "");
    const compatibility = String(form.get("compatibility") || "1");
    const file = form.get("archive");
    if (!/^\d+\.\d+\.\d+$/.test(version)) return fail("نسخه باید به شکل 1.2.3 باشد.");
    if (!title || !changelog || !file || typeof file.arrayBuffer !== "function") return fail("عنوان، توضیحات و فایل ZIP الزامی است.");
    if (file.size < 22 || file.size > 25 * 1024 * 1024) return fail("حجم ZIP باید کمتر از ۲۵ مگابایت باشد.");
    const exists = await env.DB.prepare("SELECT version FROM releases WHERE version=?").bind(version).first();
    if (exists) return fail("این شماره نسخه قبلاً ثبت شده است.", 409);
    const bytes = new Uint8Array(await file.slice(0, 4).arrayBuffer());
    if (bytes[0] !== 0x50 || bytes[1] !== 0x4b) return fail("فایل انتخاب‌شده ZIP معتبر نیست.");
    const safeName = String(file.name || "release.zip").replace(/[^a-zA-Z0-9._-]/g, "_").slice(0,100);
    const key = `releases/${version}/${crypto.randomUUID()}-${safeName}`;
    await env.RELEASES.put(key, file.stream(), { httpMetadata: { contentType: "application/zip" }, customMetadata: { version, title } });
    try {
      await env.DB.prepare("INSERT INTO releases (version,title,changelog,compatibility,archive_key,archive_name,archive_size,created_at) VALUES (?,?,?,?,?,?,?,?)")
        .bind(version,title,changelog,compatibility,key,safeName,file.size,Date.now()).run();
    } catch (error) {
      await env.RELEASES.delete(key);
      return fail("ثبت نسخه انجام نشد؛ شماره نسخه تکراری است.", 409);
    }
    return json({ ok: true, version, archive_name: safeName, archive_size: file.size });
  }
  if (request.method === "POST" && path === "/api/releases") {
    const b = await request.json();
    if (!/^\d+\.\d+\.\d+$/.test(b.version || "")) return fail("نسخه باید به شکل 1.2.3 باشد.");
    if (!b.title || !b.changelog) return fail("عنوان و توضیحات نسخه الزامی است.");
    try {
      await env.DB.prepare("INSERT INTO releases (version,title,changelog,compatibility,created_at) VALUES (?,?,?,?,?)")
        .bind(b.version,b.title,b.changelog,b.compatibility||"1",Date.now()).run();
    } catch { return fail("این شماره نسخه قبلاً ثبت شده است.", 409); }
    return json({ ok: true });
  }
  return fail("مسیر پیدا نشد.", 404);
}
export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const primaryDomain = String(env.PRIMARY_DOMAIN || "datadate.ir").toLowerCase();
    if (url.hostname.toLowerCase().endsWith("." + primaryDomain) && url.hostname.toLowerCase() !== "install." + primaryDomain) {
      try {
        const proxied = await proxyTenantDomain(request, env, url.hostname);
        if (proxied) return proxied;
      } catch (error) {
        return new Response("خطای اتصال دامنه: " + (error.message || "خطای داخلی"), { status: 502 });
      }
    }
    if (url.pathname.startsWith("/api/")) {
      try { return await handleApi(request, env, url); }
      catch (error) { return fail(error?.message || "خطای داخلی سرور", 500); }
    }
    const response = await env.ASSETS.fetch(request);
    const headers = new Headers(response.headers);
    headers.set("x-content-type-options", "nosniff");
    headers.set("referrer-policy", "no-referrer");
    headers.set("x-frame-options", "DENY");
    headers.set("permissions-policy", "camera=(), microphone=(), geolocation=()");
    headers.set("content-security-policy", "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com data:; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
    return new Response(response.body, { status: response.status, statusText: response.statusText, headers });
  }
};
