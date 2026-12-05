import {
  LayoutDashboard,
  Receipt,
  FileSpreadsheet,
  CreditCard,
  Plane,
  Award,
  Wallet,
  Users,
  Palette,
  CheckSquare,
  History,
  Sliders,
  ShieldCheck,
  Building,
  FileText,
  Megaphone,
  MessageSquare,
  FileCheck,
  CheckCircle2,
  QrCode,
  type LucideIcon,
} from "lucide-react";

type DashboardNavItem = {
  label: string;
  href: string;
  icon: LucideIcon;
  tabKey?: string;
  deskKey?: string;
  permKey?: string;
  altKey?: string;
};

function getRoleNavItems(userRole: string): DashboardNavItem[] {
  const role = userRole.toLowerCase().trim();

    if (role === "super_admin" || role.includes("super_admin") || role === "company") {
      return [
        { label: "Dashboard", href: "/dashboard/company?tab=overview", tabKey: "overview", icon: LayoutDashboard },
        { label: "Admin", href: "/dashboard/company?tab=admins", tabKey: "admins", icon: ShieldCheck },
        { label: "Retailer", href: "/dashboard/company?tab=retailers", tabKey: "retailers", icon: Building },
        { label: "Customer", href: "/dashboard/company?tab=customers", tabKey: "customers", icon: Users },
        { label: "Wallet Approval", href: "/dashboard/company?tab=utr", tabKey: "utr", icon: CheckSquare },
        { label: "GST Registration", href: "/dashboard/company?tab=gst-reg", tabKey: "gst-reg", icon: Building },
        { label: "GST Filing", href: "/dashboard/company?tab=gst-filing", tabKey: "gst-filing", icon: FileSpreadsheet },
        { label: "IT Filing", href: "/dashboard/company?tab=it-filing", tabKey: "it-filing", icon: FileText },
        { label: "Reports", href: "/dashboard/company?tab=ledger", tabKey: "ledger", icon: History },
        { label: "Companies", href: "/dashboard/company?tab=companies", tabKey: "companies", icon: Building },
        { label: "Tier 2 Pricing", href: "/dashboard/company?tab=pricing", tabKey: "pricing", icon: Sliders },
        { label: "Announcements", href: "/dashboard/company?tab=announcements", tabKey: "announcements", icon: Megaphone },
        { label: "White Labeling", href: "/dashboard/company?tab=branding", tabKey: "branding", icon: Palette },
        { label: "Bank & QR Settings", href: "/dashboard/company?tab=bank-accounts", tabKey: "bank-accounts", icon: QrCode },
        { label: "WhatsApp Gateway", href: "/dashboard/company?tab=whatsapp", tabKey: "whatsapp", icon: MessageSquare },
      ];
    } else if (role === "admin" || role.includes("distributor")) {
      return [
        { label: "Dashboard", href: "/dashboard/admin?tab=overview", tabKey: "overview", icon: LayoutDashboard, permKey: "overview" },
        { label: "All Service Approvals", href: "/dashboard/admin?tab=service-approvals", tabKey: "service-approvals", icon: CheckCircle2, permKey: "overview" },
        { label: "Wallet Approval", href: "/dashboard/admin?tab=approvals", tabKey: "approvals", icon: CheckSquare, permKey: "overview" },
        { label: "GST Registration", href: "/dashboard/admin?tab=gst-reg", tabKey: "gst-reg", icon: Building, permKey: "gst_registration" },
        { label: "GST Filing", href: "/dashboard/admin?tab=gst-filing", tabKey: "gst-filing", icon: FileSpreadsheet, permKey: "gstr_filing" },
        { label: "IT Filing", href: "/dashboard/admin?tab=it-filing", tabKey: "it-filing", icon: FileText, permKey: "itr_filing" },
        { label: "Reports", href: "/dashboard/admin?tab=reports", tabKey: "reports", icon: History, permKey: "reports" },
      ];
    } else if (role.includes("customer") || role.includes("operator") || role.includes("employee")) {
      return [
        { label: "Dashboard", href: "/dashboard/customer?tab=overview", tabKey: "overview", icon: LayoutDashboard },
        { label: "My Filings", href: "/dashboard/customer?tab=my_filings", tabKey: "my_filings", icon: FileCheck },
        { label: "Receipts", href: "/dashboard/customer?tab=receipts", tabKey: "receipts", icon: Receipt },
      ];
    } else {
      // Retailer Store POS (Tier 3)
      return [
        { label: "Dashboard", href: "/dashboard/retailer?desk=overview", deskKey: "overview", icon: LayoutDashboard, permKey: "overview" },
        { label: "Wallet", href: "/dashboard/retailer?desk=wallet", deskKey: "wallet", icon: Wallet, permKey: "wallet" },
        { label: "Customer", href: "/dashboard/retailer?desk=customers", deskKey: "customers", icon: Users, permKey: "customer_desk", altKey: "customers" },
        { label: "GST Filing", href: "/dashboard/retailer?desk=gstr_filing", deskKey: "gstr_filing", icon: FileSpreadsheet, permKey: "gstr_filing" },
        { label: "GST Registration", href: "/dashboard/retailer?desk=gst_reg", deskKey: "gst_reg", icon: Building, permKey: "gst_registration", altKey: "gst_reg" },
        { label: "IT Filing", href: "/dashboard/retailer?desk=itr", deskKey: "itr", icon: FileText, permKey: "itr_filing", altKey: "itr" },
        { label: "Eseva Services", href: "/dashboard/retailer?desk=esevai", deskKey: "esevai", icon: Award, permKey: "esevai" },
        { label: "Pan Card", href: "/dashboard/retailer?desk=pan", deskKey: "pan", icon: CreditCard, permKey: "pan_card", altKey: "pan" },
        { label: "Passport", href: "/dashboard/retailer?desk=passport", deskKey: "passport", icon: Plane, permKey: "passport" },
        { label: "Report", href: "/dashboard/retailer?desk=reports", deskKey: "reports", icon: History, permKey: "reports" },
      ];
    }
}

export function getDashboardNavItems(userRole: string, enabledServices: string[] | null) {
  return getRoleNavItems(userRole).filter(item => {
    if (!item.permKey || item.permKey === "overview") return true;
    if (!enabledServices) return false;
    if (enabledServices.includes("all")) return true;
    return enabledServices.includes(item.permKey) || (item.altKey && enabledServices.includes(item.altKey));
  });
}
