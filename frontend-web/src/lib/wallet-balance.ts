const walletAmountFormatter = new Intl.NumberFormat("en-IN", {
  style: "currency",
  currency: "INR",
});

export function formatWalletBalance(balance: number | string | null | undefined): string {
  if (balance == null || (typeof balance === "string" && balance.trim() === "")) return "—";
  const amount = Number(balance);
  return Number.isFinite(amount) ? walletAmountFormatter.format(amount) : "—";
}
