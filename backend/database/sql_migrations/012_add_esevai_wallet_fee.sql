-- Existing applications were submitted without a wallet debit.
ALTER TABLE public.esevai_applications
    ADD COLUMN IF NOT EXISTS portal_fee numeric(10,2) NOT NULL DEFAULT 0;
