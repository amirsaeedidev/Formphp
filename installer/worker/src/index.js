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
    return json({ ok: true, project_ref: projectRef, project });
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
    const result = await env.DB.prepare("SELECT id, name, slug, domain, account_id, account_name, pages_project, pages_url, supabase_url, booking_slug, current_version, status, last_checked_at, notes, created_at, updated_at FROM customers ORDER BY created_at DESC").all();
    return json({ ok: true, customers: result.results || [] });
  }
  if (request.method === "POST" && path === "/api/customers") {
    const b = await request.json();
    const required = ["name", "slug", "account_id", "cloudflare_token", "supabase_url", "publishable_key", "booking_slug", "turnstile_site_key", "supabase_access_token", "turnstile_secret_key"];
    for (const field of required) if (typeof b[field] !== "string" || !b[field].trim()) return fail(`فیلد ${field} الزامی است.`);
    if (!/^[a-z0-9][a-z0-9-]{1,48}$/.test(b.slug)) return fail("شناسه مشتری فقط حروف کوچک انگلیسی، عدد و خط تیره باشد.");
    if (!/^https:\/\/[a-z0-9-]+\.supabase\.co$/.test(b.supabase_url)) return fail("آدرس Supabase معتبر نیست.");
    const verified = await cloudflare("/user/tokens/verify", b.cloudflare_token);
    if (verified.status !== "active") return fail("Cloudflare API Token فعال نیست.", 422);
    const accounts = await cloudflare("/accounts?per_page=100", b.cloudflare_token);
    const account = (accounts || []).find(a => a.id === b.account_id);
    if (!account) return fail("این Token به Account ID انتخاب‌شده دسترسی ندارد.", 403);
    const parsedSupabase = new URL(b.supabase_url);
    const projectRef = parsedSupabase.hostname.match(/^([a-z0-9]{20})\.supabase\.co$/)?.[1];
    if (!projectRef) return fail('آدرس Supabase معتبر نیست.');
    await verifySupabaseProject(projectRef, b.supabase_access_token.trim());
    const encrypted = await encryptSecret(b.cloudflare_token, env);
    const supabaseTokenEncrypted = await encryptSecret(b.supabase_access_token.trim(), env);
    const turnstileSecretEncrypted = await encryptSecret(b.turnstile_secret_key.trim(), env);
    const id = crypto.randomUUID();
    await env.DB.prepare(`INSERT INTO customers
      (id,name,slug,domain,account_id,account_name,cloudflare_token_enc,supabase_url,publishable_key,booking_slug,turnstile_site_key,supabase_access_token_enc,turnstile_secret_enc,project_ref,pages_project,pages_url,current_version,status,notes,created_at,updated_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)`)
      .bind(id,b.name.trim(),b.slug.trim(),(b.domain||"").trim(),b.account_id,account.name,encrypted,b.supabase_url,b.publishable_key,b.booking_slug,b.turnstile_site_key,supabaseTokenEncrypted,turnstileSecretEncrypted,projectRef,"","", "", "pending",(b.notes||"").trim(),Date.now(),Date.now()).run();
    return json({ ok: true, id });
  }
  const customerMatch = path.match(/^\/api\/customers\/([0-9a-f-]+)(?:\/(check|create-pages|configure-pages|notes))?$/i);
  if (customerMatch) {
    const [, id, action] = customerMatch;
    const customer = await env.DB.prepare("SELECT * FROM customers WHERE id=?").bind(id).first();
    if (!customer) return fail("مشتری پیدا نشد.", 404);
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
          formStatus = r.ok ? "reachable" : `http_${r.status}`;
        } catch { formStatus = "unreachable"; }
      }
      const status = cfStatus === "connected" && formStatus === "reachable" ? "connected" : cfStatus === "error" ? "error" : "attention";
      await env.DB.prepare("UPDATE customers SET status=?, pages_url=?, last_checked_at=?, updated_at=? WHERE id=?")
        .bind(status,pagesUrl,Date.now(),Date.now(),id).run();
      return json({ ok: true, status, cloudflare: cfStatus, form: formStatus, latest_deployment: latest, error: cfError });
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
