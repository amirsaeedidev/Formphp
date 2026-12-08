PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS settings (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS admin_sessions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  token_hash TEXT NOT NULL UNIQUE,
  csrf_token TEXT NOT NULL,
  expires_at INTEGER NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_admin_sessions_expiry ON admin_sessions(expires_at);

CREATE TABLE IF NOT EXISTS customers (
  id TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  slug TEXT NOT NULL UNIQUE,
  domain TEXT NOT NULL DEFAULT '',
  account_id TEXT NOT NULL,
  account_name TEXT NOT NULL DEFAULT '',
  cloudflare_token_enc TEXT NOT NULL,
  supabase_url TEXT NOT NULL,
  publishable_key TEXT NOT NULL,
  booking_slug TEXT NOT NULL,
  turnstile_site_key TEXT NOT NULL DEFAULT '',
  pages_project TEXT NOT NULL DEFAULT '',
  pages_url TEXT NOT NULL DEFAULT '',
  current_version TEXT NOT NULL DEFAULT '',
  status TEXT NOT NULL DEFAULT 'pending',
  last_checked_at INTEGER,
  notes TEXT NOT NULL DEFAULT '',
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_customers_status ON customers(status);
CREATE INDEX IF NOT EXISTS idx_customers_account ON customers(account_id);

CREATE TABLE IF NOT EXISTS releases (
  version TEXT PRIMARY KEY,
  title TEXT NOT NULL,
  changelog TEXT NOT NULL,
  compatibility TEXT NOT NULL DEFAULT '1',
  archive_key TEXT NOT NULL DEFAULT '',
  archive_name TEXT NOT NULL DEFAULT '',
  archive_size INTEGER NOT NULL DEFAULT 0,
  created_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS login_attempts (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  ip_hash TEXT NOT NULL,
  attempted_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_login_attempts_ip_time ON login_attempts(ip_hash, attempted_at);
