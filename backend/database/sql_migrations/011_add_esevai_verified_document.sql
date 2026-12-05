-- The shared approval queue reads and writes verified proof for e-Sevai applications.
ALTER TABLE public.esevai_applications
    ADD COLUMN IF NOT EXISTS verified_doc_url TEXT;
