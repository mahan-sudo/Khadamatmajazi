-- Blu Telegram Services — PostgreSQL schema (stage 1)
-- Money is integer Toman (bigint). Never float for money.
CREATE TABLE IF NOT EXISTS admins (
  id BIGSERIAL PRIMARY KEY,
  username TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'admin' CHECK (role IN ('super_admin','admin','support')),
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  last_login_at TIMESTAMPTZ
);
CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGSERIAL PRIMARY KEY,
  username TEXT NOT NULL,
  ip TEXT NOT NULL DEFAULT '',
  success BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_login_attempts_user_time ON login_attempts(username, created_at DESC);

-- Sensitive user fields are never stored in plaintext:
-- telegram_id_hash = HMAC lookup hash (env pepper), *_enc = libsodium
-- secretbox ciphertext (env DATA_ENCRYPTION_KEY). A leaked database or
-- backup alone does not reveal telegram ids / usernames / names.
CREATE TABLE IF NOT EXISTS users (
  id BIGSERIAL PRIMARY KEY,
  telegram_id_hash TEXT UNIQUE,
  telegram_id_enc TEXT,
  username_enc TEXT,
  display_name_enc TEXT,
  wallet_balance BIGINT NOT NULL DEFAULT 0 CHECK (wallet_balance >= 0),
  is_blocked BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket_key TEXT NOT NULL,
  window_start TIMESTAMPTZ NOT NULL,
  hits INT NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket_key, window_start)
);

CREATE TABLE IF NOT EXISTS services (
  id BIGSERIAL PRIMARY KEY,
  code TEXT NOT NULL UNIQUE,
  title_fa TEXT NOT NULL,
  category TEXT NOT NULL,
  unit TEXT NOT NULL DEFAULT 'عدد',
  price_toman BIGINT NOT NULL DEFAULT 0 CHECK (price_toman >= 0),
  min_qty BIGINT NOT NULL DEFAULT 1 CHECK (min_qty > 0),
  max_qty BIGINT NOT NULL DEFAULT 1000000 CHECK (max_qty >= min_qty),
  provider TEXT NOT NULL DEFAULT 'not_connected',
  provider_status TEXT NOT NULL DEFAULT 'not_connected'
    CHECK (provider_status IN ('not_connected','connected','disabled','error')),
  is_enabled BOOLEAN NOT NULL DEFAULT FALSE,
  sort_order INT NOT NULL DEFAULT 0,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS orders (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id),
  service_id BIGINT NOT NULL REFERENCES services(id),
  quantity BIGINT NOT NULL CHECK (quantity > 0),
  unit_price_toman BIGINT NOT NULL CHECK (unit_price_toman >= 0),
  total_toman BIGINT NOT NULL CHECK (total_toman >= 0),
  target TEXT NOT NULL DEFAULT '',
  payload JSONB NOT NULL DEFAULT '{}'::jsonb,
  status TEXT NOT NULL DEFAULT 'pending_delivery'
    CHECK (status IN ('pending_delivery','delivering','delivered','failed','refunded','cancelled')),
  idempotency_key TEXT NOT NULL UNIQUE,
  provider_ref TEXT,
  failure_reason TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  delivered_at TIMESTAMPTZ
);
CREATE INDEX IF NOT EXISTS idx_orders_user_time ON orders(user_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_orders_status_time ON orders(status, created_at);

CREATE TABLE IF NOT EXISTS wallet_ledger (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id),
  order_id BIGINT REFERENCES orders(id),
  kind TEXT NOT NULL CHECK (kind IN ('topup','purchase','refund','admin_adjust','bonus')),
  amount_toman BIGINT NOT NULL, -- signed: + credit, - debit
  balance_before BIGINT NOT NULL,
  balance_after BIGINT NOT NULL CHECK (balance_after >= 0),
  idempotency_key TEXT NOT NULL UNIQUE,
  note TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_ledger_user_time ON wallet_ledger(user_id, created_at DESC);

CREATE TABLE IF NOT EXISTS settings (
  key TEXT PRIMARY KEY,
  value TEXT NOT NULL DEFAULT '',
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGSERIAL PRIMARY KEY,
  actor_type TEXT NOT NULL DEFAULT 'admin',
  actor_id BIGINT,
  action TEXT NOT NULL,
  entity TEXT NOT NULL DEFAULT '',
  entity_id TEXT NOT NULL DEFAULT '',
  details JSONB NOT NULL DEFAULT '{}'::jsonb,
  ip TEXT NOT NULL DEFAULT '',
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_audit_time ON audit_log(created_at DESC);

INSERT INTO services(code,title_fa,category,unit,min_qty,max_qty,sort_order) VALUES
 ('stars','استارز تلگرام','telegram','استارز',50,100000,1),
 ('stars_reaction','ری‌اکشن استارزی پست کانال','telegram','استارز',1,100000,2),
 ('gift_stars','گیفت استارزی (تدی/قلب/رز و…)','telegram','گیفت',1,1000,3),
 ('channel_views','ویو پست کانال','telegram','ویو',100,10000000,4),
 ('channel_reactions','ری‌اکشن پست کانال','telegram','ری‌اکشن',10,1000000,5),
 ('gram','ارز GRAM (TON سابق)','crypto','GRAM',1,100000,6),
 ('trx','ارز TRX (ترون)','crypto','TRX',1,1000000,7),
 ('premium_3','پرمیوم تلگرام ۳ ماهه','telegram','ماه',1,1,8),
 ('premium_6','پرمیوم تلگرام ۶ ماهه','telegram','ماه',1,1,9),
 ('premium_12','پرمیوم تلگرام ۱۲ ماهه','telegram','ماه',1,1,10)
ON CONFLICT (code) DO NOTHING;

INSERT INTO settings(key,value) VALUES
 ('shop_name','Blu Telegram Services'),
 ('support_handle','BluMRKT'),
 ('maintenance','0')
ON CONFLICT (key) DO NOTHING;

-- Bot conversation state + webhook replay guard + support tickets.
CREATE TABLE IF NOT EXISTS bot_states (
  user_id BIGINT PRIMARY KEY REFERENCES users(id),
  state TEXT NOT NULL DEFAULT 'idle',
  data JSONB NOT NULL DEFAULT '{}'::jsonb,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS processed_updates (
  update_id BIGINT PRIMARY KEY,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS support_tickets (
  id BIGSERIAL PRIMARY KEY,
  user_id BIGINT NOT NULL REFERENCES users(id),
  message TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','answered','closed')),
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS idx_tickets_user_time ON support_tickets(user_id, created_at DESC);

-- Gift sales account connection (dedicated account, never the owner's main
-- account). Phone/session/identity are libsodium-encrypted (env key) only;
-- login code and 2FA password are never stored anywhere.
CREATE TABLE IF NOT EXISTS gift_account (
  id INT PRIMARY KEY CHECK (id = 1),
  status TEXT NOT NULL DEFAULT 'not_connected'
    CHECK (status IN ('not_connected','awaiting_code','awaiting_2fa','connected','test_failed','error')),
  phone_enc TEXT,
  session_enc TEXT,
  pending_session_enc TEXT,
  telegram_id_enc TEXT,
  username_enc TEXT,
  display_name_enc TEXT,
  code_attempts INT NOT NULL DEFAULT 0,
  password_attempts INT NOT NULL DEFAULT 0,
  login_expires_at TIMESTAMPTZ,
  connected_at TIMESTAMPTZ,
  last_test_at TIMESTAMPTZ,
  last_test_ok BOOLEAN,
  last_test_attempts INT NOT NULL DEFAULT 0,
  last_error TEXT NOT NULL DEFAULT '',
  updated_by BIGINT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
INSERT INTO gift_account(id) VALUES (1) ON CONFLICT (id) DO NOTHING;
