const JSON_HEADERS = {
  "content-type": "application/json; charset=utf-8",
  "cache-control": "no-store, max-age=0",
  "x-content-type-options": "nosniff",
  "referrer-policy": "strict-origin-when-cross-origin",
};

function reply(payload, status = 200) {
  return new Response(JSON.stringify(payload), {
    status,
    headers: JSON_HEADERS,
  });
}

function getConfig(env) {
  const supabaseUrl = String(env.SUPABASE_URL || "").trim().replace(/\/$/, "");
  const publishableKey = String(env.SUPABASE_PUBLISHABLE_KEY || "").trim();
  const slug = String(env.PUBLIC_BOOKING_SLUG || "").trim();

  let parsed;
  try {
    parsed = new URL(supabaseUrl);
  } catch {
    throw new Error("SUPABASE_URL is missing or invalid");
  }

  if (parsed.protocol !== "https:" && env.APP_ENV !== "development") {
    throw new Error("SUPABASE_URL must use HTTPS");
  }
  if (!parsed.hostname.endsWith(".supabase.co") && env.APP_ENV !== "development") {
    throw new Error("Only the configured Supabase project host is allowed");
  }
  if (!publishableKey.startsWith("sb_publishable_") && !publishableKey.startsWith("eyJ")) {
    throw new Error("SUPABASE_PUBLISHABLE_KEY is missing or invalid");
  }
  if (!/^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$/i.test(slug)) {
    throw new Error("PUBLIC_BOOKING_SLUG is missing or invalid");
  }
  return { supabaseUrl, publishableKey, slug };
}

function checkSameOrigin(request) {
  const origin = request.headers.get("origin");
  if (!origin) return true;
  try {
    return new URL(origin).origin === new URL(request.url).origin;
  } catch {
    return false;
  }
}

async function verifyTurnstile(token, request, env) {
  if (env.APP_ENV === "development" && !env.TURNSTILE_SECRET_KEY) return true;
  const secret = String(env.TURNSTILE_SECRET_KEY || "");
  if (!secret || !token) return false;

  const body = new URLSearchParams();
  body.set("secret", secret);
  body.set("response", token);
  const remoteIp = request.headers.get("CF-Connecting-IP");
  if (remoteIp) body.set("remoteip", remoteIp);

  try {
    const response = await fetch("https://challenges.cloudflare.com/turnstile/v0/siteverify", {
      method: "POST",
      body,
      headers: { "content-type": "application/x-www-form-urlencoded" },
    });
    if (!response.ok) return false;
    const result = await response.json();
    return result.success === true;
  } catch {
    return false;
  }
}

export async function publicConfig({ env }) {
  const siteKey = String(env.TURNSTILE_SITE_KEY || "");
  let supabaseReady = false;
  try { getConfig(env); supabaseReady = true; } catch { supabaseReady = false; }
  const turnstileReady = Boolean(siteKey && (env.TURNSTILE_SECRET_KEY || env.APP_ENV === "development"));
  return reply({
    configured: supabaseReady && turnstileReady,
    turnstileSiteKey: siteKey,
  });
}

export async function proxyBooking(context, action) {
  const { request, env } = context;
  if (!checkSameOrigin(request)) return reply({ error: "origin_not_allowed" }, 403);

  let config;
  try {
    config = getConfig(env);
  } catch (error) {
    return reply({ error: "form_not_configured", detail: error.message }, 503);
  }

  const allowed = {
    catalog: ["GET"],
    slots: ["GET"],
    book: ["POST"],
    lookup: ["POST"],
  };
  if (!allowed[action]?.includes(request.method)) {
    return reply({ error: "method_not_allowed" }, 405);
  }

  let body = null;
  let reference = "";
  if (request.method === "POST") {
    const length = Number(request.headers.get("content-length") || 0);
    if (length > 7_000_000) return reply({ error: "request_too_large" }, 413);
    const type = request.headers.get("content-type") || "";
    if (!type.includes("application/json")) return reply({ error: "invalid_content_type" }, 415);
    try {
      body = await request.json();
    } catch {
      return reply({ error: "invalid_json" }, 400);
    }
    if (action === "lookup") {
      reference = String(body.reference || "").trim().toUpperCase();
      if (!/^DT-[A-F0-9]{16}$/.test(reference)) {
        return reply({ error: "invalid_tracking_code" }, 400);
      }
    }
    if (action === "book") {
      const passed = await verifyTurnstile(String(body.turnstile_token || ""), request, env);
      if (!passed) return reply({ error: "human_verification_failed" }, 403);
      // Forward the short-lived token so Supabase independently verifies it.
      const name = String(body.name || "").trim();
      const phone = String(body.phone || "").replace(/[^0-9+]/g, "");
      if (name.length < 2 || name.length > 60 || phone.length < 10 || phone.length > 16) {
        return reply({ error: "invalid_customer_details" }, 422);
      }
    }
    if (action === "lookup") {
      const passed = await verifyTurnstile(String(body.turnstile_token || ""), request, env);
      if (!passed) return reply({ error: "human_verification_failed" }, 403);
    }
  }

  const upstreamUrl = new URL(config.supabaseUrl + "/functions/v1/public-booking");
  upstreamUrl.searchParams.set("action", action);
  upstreamUrl.searchParams.set("slug", config.slug);

  if (action === "slots") {
    const incoming = new URL(request.url);
    const serviceId = incoming.searchParams.get("service_id") || "";
    const date = incoming.searchParams.get("date") || "";
    if (!/^\d+$/.test(serviceId) || !/^\d{4}-\d{2}-\d{2}$/.test(date)) {
      return reply({ error: "invalid_request" }, 400);
    }
    upstreamUrl.searchParams.set("service_id", serviceId);
    upstreamUrl.searchParams.set("date", date);
  }
  if (action === "lookup") {
    upstreamUrl.searchParams.set("reference", reference);
    upstreamUrl.searchParams.set("turnstile_token", String(body.turnstile_token || ""));
  }

  const headers = new Headers({
    apikey: config.publishableKey,
    authorization: "Bearer " + config.publishableKey,
    accept: "application/json",
  });
  const cloudflareClientIp = request.headers.get("CF-Connecting-IP");
  if (cloudflareClientIp) headers.set("x-forwarded-for", cloudflareClientIp);
  if (body !== null) headers.set("content-type", "application/json");

  try {
    const upstream = await fetch(upstreamUrl, {
      method: action === "book" ? "POST" : action === "lookup" ? "GET" : "GET",
      headers,
      body: action === "book" ? JSON.stringify(body) : undefined,
    });
    const text = await upstream.text();
    let payload;
    try {
      payload = JSON.parse(text);
    } catch {
      payload = { error: "upstream_invalid_response" };
    }
    return reply(payload, upstream.status);
  } catch {
    return reply({ error: "booking_service_unavailable" }, 502);
  }
}
