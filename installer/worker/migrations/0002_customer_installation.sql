-- Additional encrypted credentials and installation state for the automated installer.
ALTER TABLE customers ADD COLUMN supabase_access_token_enc TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN turnstile_secret_enc TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN project_ref TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN pages_deployment_id TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN install_steps_json TEXT NOT NULL DEFAULT '[]';
ALTER TABLE customers ADD COLUMN install_error TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN install_updated_at INTEGER;
