"use client";

import { useEffect, useState } from "react";
import { ArrowUpRight, QrCode, X } from "lucide-react";
import { QRCodeSVG } from "qrcode.react";
import { secureApiCall } from "@/lib/crypto";
import { buildUpiPaymentUri } from "@/lib/upi-payment";

interface UpiQrModalProps {
  isOpen: boolean;
  onClose: () => void;
  onSubmitReference: () => void;
}

export default function UpiQrModal({ isOpen, onClose, onSubmitReference }: UpiQrModalProps) {
  const [amount, setAmount] = useState("5000");
  const [config, setConfig] = useState<{ vpa: string; payee_name: string } | null>(null);
  const [loading, setLoading] = useState(true);
  const [reference, setReference] = useState("");

  useEffect(() => {
    if (!isOpen) return;
    let cancelled = false;
    setReference(`TXN${Date.now()}`);
    setLoading(true);
    secureApiCall("/api/v1/company/bank-accounts").then(({ ok, data }) => {
      if (cancelled) return;
      const settings = ok && data?.primary_account?.upi_id ? data.primary_upi : null;
      setConfig(typeof settings?.vpa === "string" && typeof settings?.payee_name === "string" ? settings : null);
      setLoading(false);
    });
    return () => {
      cancelled = true;
      setConfig(null);
      setLoading(true);
    };
  }, [isOpen]);

  if (!isOpen) return null;

  const numericAmount = Number(amount);
  const validAmount = /^\d+(\.\d{1,2})?$/.test(amount) && numericAmount >= 100 && numericAmount <= 500000;
  const configuredPayee = config && buildUpiPaymentUri(config.vpa, config.payee_name);
  const uri = !loading && config && validAmount
    ? buildUpiPaymentUri(config.vpa, config.payee_name, numericAmount, reference)
    : null;

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/70 p-4 backdrop-blur-sm">
      <div role="dialog" aria-modal="true" aria-label="Dynamic UPI QR Top-Up" className="max-h-[92vh] w-full max-w-md overflow-auto rounded-3xl border border-slate-200 bg-white shadow-2xl">
        <div className="flex items-center justify-between bg-gradient-to-r from-blue-900 to-slate-900 p-5 text-white">
          <div className="flex items-center gap-3">
            <div className="rounded-2xl bg-amber-400 p-2.5 text-slate-950"><QrCode className="h-5 w-5" /></div>
            <div>
              <h3 className="text-base font-bold">Dynamic UPI QR Top-Up</h3>
              <p className="text-xs text-blue-200">Wallet credit after UTR approval</p>
            </div>
          </div>
          <button type="button" onClick={onClose} aria-label="Close UPI top-up" className="rounded-full bg-white/10 p-2">
            <X className="h-4 w-4" />
          </button>
        </div>
        <div className="space-y-4 p-6">
          <div className="grid grid-cols-4 gap-2">
            {[1000, 2500, 5000, 10000].map(value => (
              <button key={value} type="button" aria-pressed={amount === String(value)} onClick={() => setAmount(String(value))}
                className="rounded-xl border border-slate-200 px-1 py-2 text-xs font-bold aria-pressed:border-blue-600 aria-pressed:bg-blue-600 aria-pressed:text-white">
                ₹{value.toLocaleString("en-IN")}
              </button>
            ))}
          </div>
          <label className="block text-xs font-bold text-slate-700">
            Top-up amount (₹)
            <input type="number" min="100" max="500000" step="0.01" value={amount}
              onChange={event => setAmount(event.target.value)}
              className="mt-1 w-full rounded-xl border border-slate-300 bg-slate-50 px-3 py-2" />
          </label>
          <div className="space-y-2 rounded-2xl border border-slate-200 bg-slate-50 p-4 text-center">
            {loading ? <p role="status">Loading UPI settings…</p> :
              !configuredPayee ? <p role="status">UPI payment details are unavailable.</p> :
              !uri ? <p role="status">Enter an amount from ₹100 to ₹5,00,000 with up to two decimal places.</p> : (
                <>
                  <p className="text-xs font-bold">Scan via any UPI app</p>
                  <QRCodeSVG title="Retailer UPI payment QR" role="img" value={uri} size={224} level="M" marginSize={4} className="mx-auto max-w-full" />
                  <p className="text-xs font-semibold">VPA: {config?.vpa}</p>
                  <p className="text-xs text-slate-600">Payee: {config?.payee_name}</p>
                  <p className="text-xs text-slate-600">GPay · PhonePe · Paytm · BHIM</p>
                </>
              )}
          </div>
          {uri && (
            <a href={uri} className="flex items-center justify-center gap-2 rounded-xl bg-slate-100 py-2 text-xs font-bold text-slate-800">
              Open in UPI app <ArrowUpRight className="h-4 w-4" />
            </a>
          )}
          <button type="button" onClick={onSubmitReference} className="w-full rounded-xl bg-emerald-700 py-3 text-xs font-bold text-white">
            Submit UTR after payment
          </button>
        </div>
      </div>
    </div>
  );
}
