-- Additional encrypted credentials and installation state for the automated installer.
ALTER TABLE customers ADD COLUMN supabase_access_token_enc TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN turnstile_secret_enc TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN project_ref TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN pages_deployment_id TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN install_steps_json TEXT NOT NULL DEFAULT '[]';
ALTER TABLE customers ADD COLUMN install_error TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN install_updated_at INTEGER;

CREATE UNIQUE INDEX IF NOT EXISTS idx_customers_domain_unique ON customers(domain) WHERE domain <> '';
CREATE UNIQUE INDEX IF NOT EXISTS idx_customers_project_ref_unique ON customers(project_ref) WHERE project_ref <> '';
