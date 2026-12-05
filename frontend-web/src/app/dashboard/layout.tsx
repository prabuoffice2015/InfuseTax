"use client";

import React from "react";
import { usePathname } from "next/navigation";
import Sidebar from "@/components/dashboard/Sidebar";
import Navbar from "@/components/dashboard/Navbar";
import MobileBottomNav from "@/components/dashboard/MobileBottomNav";
import AuthGuard from "@/components/dashboard/AuthGuard";

export default function DashboardLayout({
  children,
}: {
  children: React.ReactNode;
}) {
  const pathname = usePathname();

  const getRoleFromPath = () => {
    if (pathname.includes("/dashboard/company")) return "super_admin";
    if (pathname.includes("/dashboard/distributor") || pathname.includes("/dashboard/admin")) return "admin";
    if (pathname.includes("/dashboard/customer")) return "customer";
    if (pathname.includes("/dashboard/operator")) return "customer";
    return "retailer";
  };

  const role = getRoleFromPath();

  return (
    <AuthGuard>
      <div className="min-h-screen bg-slate-100 flex flex-col md:flex-row pb-16 md:pb-0">
        {/* Role-Aware Sidebar */}
        <Sidebar currentRole={role} />

        {/* Main Content Area */}
        <div className="flex-1 flex flex-col min-w-0">
          <Navbar />

          <main className="p-4 sm:p-6 md:p-8 flex-1 overflow-y-auto">
            <div className="max-w-7xl mx-auto">
              {children}
            </div>
          </main>
        </div>

        {/* Mobile Bottom Navigation Bar */}
        <MobileBottomNav />
      </div>
    </AuthGuard>
  );
}
