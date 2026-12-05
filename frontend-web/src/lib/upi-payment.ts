export function buildUpiPaymentUri(vpa: string, payee: string, amount?: number, reference?: string): string | null {
  const address = vpa.trim();
  const name = payee.trim();
  if (!/^[A-Za-z0-9._-]+@[A-Za-z0-9.-]+$/.test(address) || !name) return null;
  if (amount !== undefined && (!Number.isFinite(amount) || amount <= 0)) return null;

  const params = new URLSearchParams({ pa: address, pn: name, cu: "INR" });
  if (amount !== undefined) params.set("am", amount.toFixed(2));
  if (reference) params.set("tr", reference);
  return `upi://pay?${params.toString().replace(/\+/g, "%20")}`;
}
