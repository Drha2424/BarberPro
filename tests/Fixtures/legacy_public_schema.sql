-- Bentuk struktur public schema untuk uji lokal.
-- Bukan skrip untuk dijalankan ke database produksi.
-- Dipakai test Postgres: UUID, user_id/payment_method nullable, varchar(50),
-- CHECK, dan ON DELETE SET NULL. Tidak membuat tabel migrations.

CREATE EXTENSION IF NOT EXISTS "uuid-ossp";

CREATE TABLE users (
    id uuid PRIMARY KEY DEFAULT uuid_generate_v4(),
    name varchar(255) NOT NULL,
    email varchar(255) NOT NULL UNIQUE,
    password varchar(255) NOT NULL,
    phone varchar(20) NULL,
    role varchar(20) NULL DEFAULT 'customer',
    created_at timestamptz(6) NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT users_role_check CHECK (role IN ('admin', 'customer'))
);

CREATE TABLE password_reset_tokens (
    email varchar(255) PRIMARY KEY,
    token varchar(255) NOT NULL,
    created_at timestamp(6) NULL
);

CREATE TABLE services (
    id uuid PRIMARY KEY DEFAULT uuid_generate_v4(),
    name varchar(255) NOT NULL,
    price numeric(12, 2) NOT NULL,
    duration_minutes integer NOT NULL,
    is_active boolean NULL DEFAULT true,
    created_at timestamptz(6) NULL DEFAULT CURRENT_TIMESTAMP,
    description text NULL,
    icon varchar(50) NULL,
    badge varchar(50) NULL
);

CREATE TABLE time_slots (
    id uuid PRIMARY KEY DEFAULT uuid_generate_v4(),
    slot_time time(6) NOT NULL UNIQUE,
    capacity integer NOT NULL DEFAULT 1,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz(6) NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT time_slots_capacity_check CHECK (capacity >= 0)
);

CREATE TABLE reservations (
    id uuid PRIMARY KEY DEFAULT uuid_generate_v4(),
    booking_code varchar(50) NOT NULL UNIQUE,
    customer_name varchar(255) NOT NULL,
    customer_phone varchar(20) NOT NULL,
    service_id uuid NULL REFERENCES services (id) ON DELETE RESTRICT,
    booking_date date NOT NULL,
    booking_time time(6) NOT NULL,
    total_price numeric(12, 2) NOT NULL,
    status varchar(50) NULL DEFAULT 'Pending',
    payment_status varchar(50) NULL DEFAULT 'Pending',
    created_at timestamptz(6) NULL DEFAULT CURRENT_TIMESTAMP,
    user_id uuid NULL REFERENCES users (id) ON DELETE SET NULL,
    notes varchar(255) NULL,
    payment_method varchar(20) NULL
);

CREATE INDEX reservations_user_id_idx ON reservations (user_id);

CREATE TABLE personal_access_tokens (
    id bigserial PRIMARY KEY,
    tokenable_type varchar(255) NOT NULL,
    tokenable_id uuid NOT NULL,
    name text NOT NULL,
    token varchar(64) NOT NULL UNIQUE,
    abilities text NULL,
    last_used_at timestamp(6) NULL,
    expires_at timestamp(6) NULL,
    created_at timestamp(6) NULL,
    updated_at timestamp(6) NULL
);

CREATE INDEX personal_access_tokens_tokenable_idx
    ON personal_access_tokens (tokenable_type, tokenable_id);
