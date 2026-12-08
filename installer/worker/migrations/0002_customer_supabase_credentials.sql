ALTER TABLE customers ADD COLUMN supabase_access_token_enc TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN turnstile_secret_enc TEXT NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN project_ref TEXT NOT NULL DEFAULT '';
