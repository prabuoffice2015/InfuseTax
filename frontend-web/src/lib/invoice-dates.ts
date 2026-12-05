export function getInvoiceDateBounds(month: string) {
  const [year, monthNumber] = month.split("-").map(Number);
  const lastDay = new Date(year, monthNumber, 0).getDate();
  return { min: `${month}-01`, max: `${month}-${lastDay}` };
}
