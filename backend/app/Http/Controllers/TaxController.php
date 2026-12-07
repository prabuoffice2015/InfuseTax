<?php

namespace App\Http\Controllers;

use App\Core\Database;
use App\Core\Response;
use App\Core\Security;
use App\Http\Middleware\AuthMiddleware;
use App\Models\User;
use App\Models\Wallet;
use App\Models\GstFiling;
use App\Models\ItrFiling;
use App\Models\AuditLedger;
use App\Models\Notification;
use App\Services\TaxEngineService;
use PDO;

class TaxController {
    /**
     * Helper to retrieve service price dynamically for tenant.
     */
    private static function getServiceRate(PDO $pdo, string $tenantId, string $serviceKey, float $defaultPrice): float {
        try {
            $stmt = $pdo->prepare("SELECT tier3_price, mrp_customer_fee FROM service_pricings WHERE tenant_id = :tid AND service_key = :sk LIMIT 1");
            $stmt->execute(['tid' => $tenantId, 'sk' => $serviceKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && isset($row['tier3_price'])) {
                return floatval($row['tier3_price']);
            }
        } catch (\Throwable $e) {}
        return $defaultPrice;
    }

    /**
     * 1. GST Registration Desk (Sole Proprietorship / Private Limited / Partnership & LLP)
     */
    public function submitGstRegistration(array $body): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database unavailable.', 500);

        $userId   = $actor['sub'] ?? $actor['id'] ?? '';
        $role     = $actor['role'] ?? 'retailer';
        $tenantId = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';

        $regType    = Security::sanitizeString($body['reg_type'] ?? 'sole_proprietorship'); // sole_proprietorship | private_limited | partnership_llp
        $tradeName  = Security::sanitizeString($body['trade_name'] ?? $body['company_name'] ?? $body['firm_name'] ?? '');
        $legalName  = Security::sanitizeString($body['legal_name'] ?? $tradeName);
        $pan        = substr(strtoupper(Security::sanitizeString($body['pan'] ?? '')), 0, 10);
        $mobile     = Security::sanitizeString($body['mobile'] ?? $body['company_mobile'] ?? $body['firm_mobile'] ?? '');
        $email      = Security::sanitizeString($body['email'] ?? $body['company_email'] ?? $body['firm_email'] ?? '');
        $state      = Security::sanitizeString($body['state'] ?? 'Tamil Nadu');
        $docsPayload = json_encode($body['documents'] ?? $body['documents_payload'] ?? (object)[]);

        if (empty($tradeName) || strlen($tradeName) < 2) {
            Response::error("Business / Trade name is mandatory.", 422);
        }
        if (empty($pan) || strlen($pan) < 5) {
            Response::error("Valid PAN or Registration number is mandatory.", 422);
        }
        $rawDocs = $body['documents'] ?? $body['documents_payload'] ?? [];
        if (is_string($rawDocs)) $rawDocs = json_decode($rawDocs, true) ?: [];
        if (!is_array($rawDocs) || $rawDocs === []) {
            Response::error("Mandatory scanned color copy documents must be attached before submitting.", 422);
        }

        // Multi-tier document approval workflow: All filings require approval from Distributor (Tier 2) or Retailer (Tier 3)
        $isOperator = in_array($role, ['operator', 'customer', 'employee']);
        $status     = 'PENDING_APPROVAL';

                $serviceKey = match($regType) {
            'sole_proprietorship' => 'gst_reg_sole_prop',
            'private_limited'     => 'gst_reg_pvt_ltd',
            'partnership_llp'     => 'gst_reg_llp',
            default               => 'gst_reg_sole_prop'
        };
        $defaultCost = match($regType) {
            'sole_proprietorship' => 1100.00,
            'private_limited'     => 1800.00,
            'partnership_llp'     => 1500.00,
            default               => 1100.00
        };
        $portalFee  = self::getServiceRate($pdo, $tenantId, $serviceKey, $defaultCost);
        $mrpFee     = floatval($body['mrp_customer_fee'] ?? 1500.00);
        $margin     = max(0.00, $mrpFee - $portalFee);

        try {
            $pdo->beginTransaction();

            $stmtW = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :uid FOR UPDATE");
            $stmtW->execute(['uid' => $userId]);
            $currBal = floatval($stmtW->fetchColumn() ?: 0.00);

            if ($currBal < $portalFee) {
                $pdo->rollBack();
                Response::error("Insufficient wallet balance (₹" . number_format($currBal, 2) . "). Required fee: ₹" . number_format($portalFee, 2) . ". Please top up.", 422);
            }

            $newBalance = $currBal - $portalFee;

            // Deduct wallet
            $stmtUp = $pdo->prepare("UPDATE wallets SET balance = :bal, updated_at = NOW() WHERE user_id = :uid");
            $stmtUp->execute(['bal' => $newBalance, 'uid' => $userId]);

            $arn = 'AA330826' . rand(1000000, 9999999) . 'Z';

            // Find parent retailer / distributor if actor is operator
            $retailerId = $userId;
            $operatorId = null;
            if ($isOperator) {
                $operatorId = $userId;
                $stmtParent = $pdo->prepare("SELECT parent_id FROM users WHERE id = :uid");
                $stmtParent->execute(['uid' => $userId]);
                $retailerId = $stmtParent->fetchColumn() ?: $userId;
            }

            // Insert GST filing record
            $stmtFiling = $pdo->prepare("
                INSERT INTO gst_filings (tenant_id, retailer_id, operator_id, arn, trade_name, legal_name, entity_type, pan, state, portal_fee, retailer_margin, status, documents_payload, created_at)
                VALUES (:tid, :rid, :oid, :arn, :trade, :legal, :etype, :pan, :state, :fee, :margin, :status, :docs, NOW())
            ");
            $stmtFiling->execute([
                'tid'    => $tenantId,
                'rid'    => $retailerId,
                'oid'    => $operatorId,
                'arn'    => $arn,
                'trade'  => $tradeName,
                'legal'  => $legalName,
                'etype'  => $regType,
                'pan'    => $pan,
                'state'  => $state,
                'fee'    => $portalFee,
                'margin' => $margin,
                'status' => $status,
                'docs'   => $docsPayload
            ]);

            // Audit Ledger Log
            AuditLedger::log(
                tenantId: $tenantId,
                referenceId: $arn,
                actorId: $userId,
                actionType: 'GST_REGISTRATION_DEBIT',
                debitUserId: $userId,
                creditUserId: null,
                amount: $portalFee,
                balanceAfter: $newBalance,
                narration: "GST Registration ({$regType}) for {$tradeName} - Status: {$status} (ARN: {$arn})"
            );

            Notification::create([
                'tenant_id'    => $tenantId,
                'title'        => "GST Registration Filed (" . $arn . ")",
                'message'      => "New application for '" . $tradeName . "' submitted for compliance verification.",
                'category'     => "filing",
                'user_id'      => $userId,
                'target_role'  => "all",
                'reference_id' => $arn,
            ]);

            $pdo->commit();

            Response::json([
                'status'         => 'success',
                'message'        => $isOperator ? 'GST Registration submitted and routed to Retailer & Distributor for document verification.' : 'GST Registration processed and ARN issued.',
                'arn'            => $arn,
                'filing_status'  => $status,
                'reg_type'       => $regType,
                'trade_name'     => $tradeName,
                'mobile'         => $mobile,
                'email'          => $email,
                'debit_amount'   => $portalFee,
                'earned_margin'  => $margin,
                'new_wallet_bal' => $newBalance,
                'filed_at'       => date('c'),
            ]);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to process GST Registration.', 500, ['details' => $e->getMessage()]);
        }
    }

    /**
     * 2. Income Tax (IT) Filing Desk (Individual & Business Person)
     */
    public function submitItFiling(array $body): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database unavailable.', 500);

        $userId   = $actor['sub'] ?? $actor['id'] ?? '';
        $role     = $actor['role'] ?? 'retailer';
        $tenantId = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';

        $filerType      = Security::sanitizeString($body['filer_type'] ?? 'individual'); // individual | business
        $customerName   = Security::sanitizeString($body['customer_name'] ?? '');
        $itLoginUser    = Security::sanitizeString($body['it_login_user'] ?? $body['pan'] ?? '');
        $itLoginPass    = Security::sanitizeString($body['it_login_password'] ?? '********');
        $pan            = substr(strtoupper(Security::sanitizeString($body['pan'] ?? '')), 0, 10);
        $aadhaar        = Security::sanitizeString($body['aadhaar'] ?? '');
        $gstNo          = strtoupper(Security::sanitizeString($body['gst_no'] ?? ''));
        $ssiMsme        = Security::sanitizeString($body['ssi_msme'] ?? '');
        $mobile         = Security::sanitizeString($body['mobile'] ?? '');
        $email          = Security::sanitizeString($body['email'] ?? '');
        $bankStatements = Security::sanitizeString($body['bank_statements_period'] ?? '01st Apr to 31st Mar (Full FY)');
        $docsPayload    = json_encode($body['documents'] ?? $body['documents_payload'] ?? (object)[]);

        if (empty($customerName) || strlen($customerName) < 2) {
            Response::error("Taxpayer customer name is mandatory.", 422);
        }
        if (empty($pan) || strlen($pan) < 5) {
            Response::error("Valid PAN is mandatory for IT return filing.", 422);
        }

        $isOperator = in_array($role, ['operator', 'customer', 'employee']);
        $status     = 'PENDING_APPROVAL';

        $portalFee  = self::getServiceRate($pdo, $tenantId, 'itr_filing', 550.00);
        $mrpFee     = floatval($body['mrp_customer_fee'] ?? 800.00);
        $margin     = max(0.00, $mrpFee - $portalFee);

        try {
            $pdo->beginTransaction();

            $stmtW = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :uid FOR UPDATE");
            $stmtW->execute(['uid' => $userId]);
            $currBal = floatval($stmtW->fetchColumn() ?: 0.00);

            if ($currBal < $portalFee) {
                $pdo->rollBack();
                Response::error("Insufficient wallet balance (₹" . number_format($currBal, 2) . "). Required fee: ₹" . number_format($portalFee, 2) . ".", 422);
            }

            $newBalance = $currBal - $portalFee;

            $stmtUp = $pdo->prepare("UPDATE wallets SET balance = :bal, updated_at = NOW() WHERE user_id = :uid");
            $stmtUp->execute(['bal' => $newBalance, 'uid' => $userId]);

            $ack = 'ITR2026' . rand(100000, 999999);

            $retailerId = $userId;
            $operatorId = null;
            if ($isOperator) {
                $operatorId = $userId;
                $stmtParent = $pdo->prepare("SELECT parent_id FROM users WHERE id = :uid");
                $stmtParent->execute(['uid' => $userId]);
                $retailerId = $stmtParent->fetchColumn() ?: $userId;
            }

            $stmtFiling = $pdo->prepare("
                INSERT INTO itr_filings (tenant_id, retailer_id, operator_id, ack_number, client_name, pan, assessment_year, itr_form, gross_salary, optimal_regime, tax_savings, net_refund, status, documents_payload, mobile, email, bank_period, portal_fee, retailer_margin, created_at)
                VALUES (:tid, :rid, :oid, :ack, :client, :pan, '2025-26', :itr_form, 0, 'OPTIMIZED_REGIME', 0, 0, :status, :docs, :mobile, :email, :bperiod, :fee, :margin, NOW())
            ");
            $stmtFiling->execute([
                'tid'      => $tenantId,
                'rid'      => $retailerId,
                'oid'      => $operatorId,
                'ack'      => $ack,
                'client'   => $customerName,
                'pan'      => $pan,
                'itr_form' => $filerType === 'business' ? 'ITR-4 (Business)' : 'ITR-1 (Individual)',
                'status'   => $status,
                'docs'     => $docsPayload,
                'mobile'   => $mobile,
                'email'    => $email,
                'bperiod'  => $bankStatements,
                'fee'      => $portalFee,
                'margin'   => $margin
            ]);

            AuditLedger::log(
                tenantId: $tenantId,
                referenceId: $ack,
                actorId: $userId,
                actionType: 'IT_FILING_DEBIT',
                debitUserId: $userId,
                creditUserId: null,
                amount: $portalFee,
                balanceAfter: $newBalance,
                narration: "Income Tax Return ({$filerType}) for {$customerName} - Status: {$status} (Ack: {$ack})"
            );

            Notification::create([
                'tenant_id'    => $tenantId,
                'title'        => "ITR Filing Filed (" . $ack . ")",
                'message'      => "Income Tax return for '" . $customerName . "' (PAN: " . $pan . ") filed successfully.",
                'category'     => "filing",
                'user_id'      => $userId,
                'target_role'  => "all",
                'reference_id' => $ack,
            ]);

            $pdo->commit();

            Response::json([
                'status'         => 'success',
                'message'        => $isOperator ? 'Income Tax Return logged and routed to Retailer & Distributor for document verification.' : 'Income Tax Return logged and ITR-V generated.',
                'ack_number'     => $ack,
                'filing_status'  => $status,
                'filer_type'     => $filerType,
                'customer_name'  => $customerName,
                'pan'            => $pan,
                'mobile'         => $mobile,
                'email'          => $email,
                'bank_period'    => $bankStatements,
                'debit_amount'   => $portalFee,
                'earned_margin'  => $margin,
                'new_wallet_bal' => $newBalance,
                'filed_at'       => date('c'),
            ]);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to submit IT filing.', 500, ['details' => $e->getMessage()]);
        }
    }

    /**
     * Legacy Form 16 Optimizer alias
     */
    public function optimizeForm16(array $body): void {
        $this->submitItFiling($body);
    }

    /**
     * 3. GST Return Filing Desk (GSTR-1 & GSTR-3B)
     */
    public function submitGstrFiling(array $body): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database unavailable.', 500);

        $userId   = $actor['sub'] ?? $actor['id'] ?? '';
        $role     = $actor['role'] ?? 'retailer';
        $tenantId = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';

        $gstin      = strtoupper(Security::sanitizeString($body['gstin'] ?? ''));
        $period     = Security::sanitizeString($body['period'] ?? 'August 2026');
        $returnType = Security::sanitizeString($body['return_type'] ?? 'GSTR-3B');
        $turnover   = floatval($body['turnover'] ?? 0);
        $outputTax  = floatval($body['output_tax'] ?? 0);
        $itcClaim   = floatval($body['itc_claim'] ?? 0);
        $docsPayload = json_encode($body['documents'] ?? $body['documents_payload'] ?? (object)[]);

        if (empty($gstin) || strlen($gstin) < 10) {
            Response::error("Valid GSTIN is mandatory.", 422);
        }
        if ($turnover <= 0) {
            Response::error("Valid taxable turnover amount is mandatory.", 422);
        }

        $isOperator = in_array($role, ['operator', 'customer', 'employee']);
        $status     = 'PENDING_APPROVAL';

        $portalFee  = self::getServiceRate($pdo, $tenantId, 'gstr_filing', 350.00);
        $mrpFee     = floatval($body['mrp_customer_fee'] ?? 500.00);
        $margin     = max(0.00, $mrpFee - $portalFee);

        try {
            $pdo->beginTransaction();

            $stmtW = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :uid FOR UPDATE");
            $stmtW->execute(['uid' => $userId]);
            $currBal = floatval($stmtW->fetchColumn() ?: 0.00);

            if ($currBal < $portalFee) {
                $pdo->rollBack();
                Response::error("Insufficient wallet balance (₹" . number_format($currBal, 2) . "). Required fee: ₹" . number_format($portalFee, 2) . ".", 422);
            }

            $newBalance = $currBal - $portalFee;

            $stmtUp = $pdo->prepare("UPDATE wallets SET balance = :bal, updated_at = NOW() WHERE user_id = :uid");
            $stmtUp->execute(['bal' => $newBalance, 'uid' => $userId]);

            $arn = 'AA330826' . rand(1000000, 9999999) . 'Z';

            $retailerId = $userId;
            $operatorId = null;
            if ($isOperator) {
                $operatorId = $userId;
                $stmtParent = $pdo->prepare("SELECT parent_id FROM users WHERE id = :uid");
                $stmtParent->execute(['uid' => $userId]);
                $retailerId = $stmtParent->fetchColumn() ?: $userId;
            }

            $stmtFiling = $pdo->prepare("
                INSERT INTO gst_filings (tenant_id, retailer_id, operator_id, arn, trade_name, legal_name, entity_type, pan, state, portal_fee, retailer_margin, status, documents_payload, created_at)
                VALUES (:tid, :rid, :oid, :arn, :trade, :legal, :etype, :pan, 'Tamil Nadu', :fee, :margin, :status, :docs, NOW())
            ");
            $stmtFiling->execute([
                'tid'    => $tenantId,
                'rid'    => $retailerId,
                'oid'    => $operatorId,
                'arn'    => $arn,
                'trade'  => "{$returnType} ({$period})",
                'legal'  => $gstin,
                'etype'  => $returnType,
                'pan'    => substr($gstin, 2, 10),
                'fee'    => $portalFee,
                'margin' => $margin,
                'status' => $status,
                'docs'   => $docsPayload
            ]);

            AuditLedger::log(
                tenantId: $tenantId,
                referenceId: $arn,
                actorId: $userId,
                actionType: 'GSTR_FILING_DEBIT',
                debitUserId: $userId,
                creditUserId: null,
                amount: $portalFee,
                balanceAfter: $newBalance,
                narration: "GST Return ({$returnType} {$period}) for {$gstin} - Status: {$status} (ARN: {$arn})"
            );

            Notification::create([
                'tenant_id'    => $tenantId,
                'title'        => "GST Return Filed (" . $arn . ")",
                'message'      => $returnType . " return for '" . $gstin . "' (" . $period . ") processed.",
                'category'     => "filing",
                'user_id'      => $userId,
                'target_role'  => "all",
                'reference_id' => $arn,
            ]);

            $pdo->commit();

            Response::json([
                'status'         => 'success',
                'message'        => $isOperator ? "{$returnType} Return submitted and routed to Retailer & Distributor for document verification." : "{$returnType} Return filed successfully.",
                'arn'            => $arn,
                'filing_status'  => $status,
                'gstin'          => $gstin,
                'period'         => $period,
                'debit_amount'   => $portalFee,
                'earned_margin'  => $margin,
                'new_wallet_bal' => $newBalance,
                'filed_at'       => date('c'),
            ]);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to submit GST return.', 500, ['details' => $e->getMessage()]);
        }
    }

    /**
     * 4. Multi-Tier Service Approvals List (For Tier 2 Distributors & Tier 3 Retailers)
     */
    public function getServiceApprovalsList(): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database unavailable.', 500);

        $userId   = $actor['sub'] ?? $actor['id'] ?? '';
        $role     = $actor['role'] ?? '';
        if (!in_array($role, ['super_admin', 'admin', 'distributor', 'retailer', 'operator', 'employee'], true)) {
            Response::error('Service review is available to staff only.', 403);
        }
        $tenantId = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';

        $items = [];

        try {
            // 1. Fetch GST Filings
            if ($role === 'super_admin') {
                $stmtGst = $pdo->prepare("
                    SELECT g.id, 
                           CASE WHEN g.filing_type = 'MONTHLY_RETURN' OR g.entity_type IN ('GSTR-1', 'GSTR-3B') THEN 'gstr_filing' ELSE 'gst_registration' END as service_category,
                           CASE WHEN g.filing_type = 'MONTHLY_RETURN' THEN 'Monthly GST Return (' || COALESCE(g.tax_period, 'Active') || ')' WHEN g.entity_type IN ('GSTR-1', 'GSTR-3B') THEN 'GST Return (' || g.entity_type || ')' ELSE 'GST Registration (' || COALESCE(g.entity_type, 'Proprietorship') || ')' END as service_name,
                           g.arn, g.trade_name as client_name, g.entity_type, g.pan, 
                           g.portal_fee as amount, g.status, g.documents_payload, g.verified_doc_url, g.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, g.trade_name) as customer_name,
                           COALESCE(u.full_name, r.full_name, 'Retailer / Operator') as operator_name, 
                           COALESCE(u.email, r.email) as operator_email, 
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(g.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM gst_filings g
                    LEFT JOIN users u ON g.operator_id = u.id
                    LEFT JOIN users r ON g.retailer_id = r.id
                    ORDER BY g.created_at DESC
                ");
                $stmtGst->execute();
            } else if ($role === 'distributor' || $role === 'admin') {
                $stmtGst = $pdo->prepare("
                    SELECT g.id, 
                           CASE WHEN g.filing_type = 'MONTHLY_RETURN' OR g.entity_type IN ('GSTR-1', 'GSTR-3B') THEN 'gstr_filing' ELSE 'gst_registration' END as service_category,
                           CASE WHEN g.filing_type = 'MONTHLY_RETURN' THEN 'Monthly GST Return (' || COALESCE(g.tax_period, 'Active') || ')' WHEN g.entity_type IN ('GSTR-1', 'GSTR-3B') THEN 'GST Return (' || g.entity_type || ')' ELSE 'GST Registration (' || COALESCE(g.entity_type, 'Proprietorship') || ')' END as service_name,
                           g.arn, g.trade_name as client_name, g.entity_type, g.pan, 
                           g.portal_fee as amount, g.status, g.documents_payload, g.verified_doc_url, g.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, g.trade_name) as customer_name,
                           COALESCE(u.full_name, r.full_name, 'Retailer / Operator') as operator_name, 
                           COALESCE(u.email, r.email) as operator_email, 
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(g.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM gst_filings g
                    LEFT JOIN users u ON g.operator_id = u.id
                    LEFT JOIN users r ON g.retailer_id = r.id
                    WHERE g.tenant_id = :tid
                    ORDER BY g.created_at DESC
                ");
                $stmtGst->execute(['tid' => $tenantId]);
            } else {
                // Retailer (Tier 3)
                $stmtGst = $pdo->prepare("
                    SELECT g.id, 
                           CASE WHEN g.filing_type = 'MONTHLY_RETURN' OR g.entity_type IN ('GSTR-1', 'GSTR-3B') THEN 'gstr_filing' ELSE 'gst_registration' END as service_category,
                           CASE WHEN g.filing_type = 'MONTHLY_RETURN' THEN 'Monthly GST Return (' || COALESCE(g.tax_period, 'Active') || ')' WHEN g.entity_type IN ('GSTR-1', 'GSTR-3B') THEN 'GST Return (' || g.entity_type || ')' ELSE 'GST Registration (' || COALESCE(g.entity_type, 'Proprietorship') || ')' END as service_name,
                           g.arn, g.trade_name as client_name, g.entity_type, g.pan, 
                           g.portal_fee as amount, g.status, g.documents_payload, g.verified_doc_url, g.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, g.trade_name) as customer_name,
                           COALESCE(u.full_name, r.full_name, 'Shop Operator') as operator_name, 
                           COALESCE(u.email, r.email) as operator_email, 
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(g.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM gst_filings g
                    LEFT JOIN users u ON g.operator_id = u.id
                    LEFT JOIN users r ON g.retailer_id = r.id
                    WHERE g.tenant_id = :tid AND (g.retailer_id = :uid OR g.operator_id = :uid)
                    ORDER BY g.created_at DESC
                ");
                $stmtGst->execute(['uid' => $userId, 'tid' => $tenantId]);
            }
            $gstRows = $stmtGst->fetchAll(PDO::FETCH_ASSOC);

            // 2. Fetch ITR Filings
            if ($role === 'super_admin') {
                $stmtItr = $pdo->prepare("
                    SELECT i.id, 'itr' as service_category, 
                           'Income Tax Return (' || COALESCE(i.itr_form, 'ITR-1') || ')' as service_name,
                           i.ack_number as arn, i.client_name, i.itr_form as entity_type, i.pan, 
                           i.portal_fee as amount, i.status, i.documents_payload, i.verified_doc_url, i.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, i.client_name) as customer_name,
                           i.mobile as client_mobile, i.email as client_email, i.bank_period,
                           u.full_name as operator_name, u.email as operator_email, u.mobile as operator_mobile,
                           to_char(i.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM itr_filings i
                    LEFT JOIN users u ON i.operator_id = u.id
                    LEFT JOIN users r ON i.retailer_id = r.id
                    ORDER BY i.created_at DESC
                ");
                $stmtItr->execute();
            } else if ($role === 'distributor' || $role === 'admin') {
                $stmtItr = $pdo->prepare("
                    SELECT i.id, 'itr' as service_category, 
                           'Income Tax Return (' || COALESCE(i.itr_form, 'ITR-1') || ')' as service_name,
                           i.ack_number as arn, i.client_name, i.itr_form as entity_type, i.pan, 
                           i.portal_fee as amount, i.status, i.documents_payload, i.verified_doc_url, i.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, i.client_name) as customer_name,
                           i.mobile as client_mobile, i.email as client_email, i.bank_period,
                           COALESCE(u.full_name, r.full_name, 'Retailer / Operator') as operator_name, 
                           COALESCE(u.email, r.email) as operator_email, 
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(i.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM itr_filings i
                    LEFT JOIN users u ON i.operator_id = u.id
                    LEFT JOIN users r ON i.retailer_id = r.id
                    WHERE i.tenant_id = :tid
                    ORDER BY i.created_at DESC
                ");
                $stmtItr->execute(['tid' => $tenantId]);
            } else {
                $stmtItr = $pdo->prepare("
                    SELECT i.id, 'itr' as service_category, 
                           'Income Tax Return (' || COALESCE(i.itr_form, 'ITR-1') || ')' as service_name,
                           i.ack_number as arn, i.client_name, i.itr_form as entity_type, i.pan, 
                           i.portal_fee as amount, i.status, i.documents_payload, i.verified_doc_url, i.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, i.client_name) as customer_name,
                           i.mobile as client_mobile, i.email as client_email, i.bank_period,
                           COALESCE(u.full_name, r.full_name, 'Shop Operator') as operator_name, 
                           COALESCE(u.email, r.email) as operator_email, 
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(i.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM itr_filings i
                    LEFT JOIN users u ON i.operator_id = u.id
                    LEFT JOIN users r ON i.retailer_id = r.id
                    WHERE i.tenant_id = :tid AND (i.retailer_id = :uid OR i.operator_id = :uid)
                    ORDER BY i.created_at DESC
                ");
                $stmtItr->execute(['uid' => $userId, 'tid' => $tenantId]);
            }
            $itrRows = $stmtItr->fetchAll(PDO::FETCH_ASSOC);

            // 3. Fetch E-Sevai Applications
            if ($role === 'super_admin') {
                $stmtEsevai = $pdo->prepare("
                    SELECT e.id, 'esevai' as service_category,
                           CASE WHEN e.service_type ILIKE '%pan%' THEN 'PAN Card Application'
                                WHEN e.service_type ILIKE '%passport%' THEN 'Passport Assistance'
                                ELSE 'E-Sevai Certificate (' || e.service_type || ')'
                           END as service_name,
                           e.id::text as arn, e.applicant_name as client_name, e.service_type as entity_type, '' as pan,
                           e.portal_fee as amount, e.status, e.documents_payload, e.verified_doc_url, e.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, e.applicant_name) as customer_name,
                           e.mobile as client_mobile, '' as client_email, '' as bank_period,
                           COALESCE(u.full_name, r.full_name, 'Retailer / Operator') as operator_name,
                           COALESCE(u.email, r.email) as operator_email,
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(e.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM esevai_applications e
                    LEFT JOIN users u ON e.customer_id = u.id
                    LEFT JOIN users r ON e.retailer_id = r.id
                    ORDER BY e.created_at DESC
                ");
                $stmtEsevai->execute();
            } else if ($role === 'distributor' || $role === 'admin') {
                $stmtEsevai = $pdo->prepare("
                    SELECT e.id, 'esevai' as service_category,
                           CASE WHEN e.service_type ILIKE '%pan%' THEN 'PAN Card Application'
                                WHEN e.service_type ILIKE '%passport%' THEN 'Passport Assistance'
                                ELSE 'E-Sevai Certificate (' || e.service_type || ')'
                           END as service_name,
                           e.id::text as arn, e.applicant_name as client_name, e.service_type as entity_type, '' as pan,
                           e.portal_fee as amount, e.status, e.documents_payload, e.verified_doc_url, e.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, e.applicant_name) as customer_name,
                           e.mobile as client_mobile, '' as client_email, '' as bank_period,
                           COALESCE(u.full_name, r.full_name, 'Retailer / Operator') as operator_name,
                           COALESCE(u.email, r.email) as operator_email,
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(e.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM esevai_applications e
                    LEFT JOIN users u ON e.customer_id = u.id
                    LEFT JOIN users r ON e.retailer_id = r.id
                    WHERE e.tenant_id = :tid
                    ORDER BY e.created_at DESC
                ");
                $stmtEsevai->execute(['tid' => $tenantId]);
            } else {
                $stmtEsevai = $pdo->prepare("
                    SELECT e.id, 'esevai' as service_category,
                           CASE WHEN e.service_type ILIKE '%pan%' THEN 'PAN Card Application'
                                WHEN e.service_type ILIKE '%passport%' THEN 'Passport Assistance'
                                ELSE 'E-Sevai Certificate (' || e.service_type || ')'
                           END as service_name,
                           e.id::text as arn, e.applicant_name as client_name, e.service_type as entity_type, '' as pan,
                           e.portal_fee as amount, e.status, e.documents_payload, e.verified_doc_url, e.rejection_remarks,
                           COALESCE(r.full_name, 'Retailer Counter') as retailer_name,
                           r.email as retailer_email, r.mobile as retailer_mobile,
                           COALESCE(u.full_name, e.applicant_name) as customer_name,
                           e.mobile as client_mobile, '' as client_email, '' as bank_period,
                           COALESCE(u.full_name, r.full_name, 'Shop Operator') as operator_name,
                           COALESCE(u.email, r.email) as operator_email,
                           COALESCE(u.mobile, r.mobile) as operator_mobile,
                           to_char(e.created_at, 'DD Mon YYYY, HH24:MI') as submitted_at
                    FROM esevai_applications e
                    LEFT JOIN users u ON e.customer_id = u.id
                    LEFT JOIN users r ON e.retailer_id = r.id
                    WHERE e.tenant_id = :tid AND e.retailer_id = :uid
                    ORDER BY e.created_at DESC
                ");
                $stmtEsevai->execute(['uid' => $userId, 'tid' => $tenantId]);
            }
            $esevaiRows = $stmtEsevai->fetchAll(PDO::FETCH_ASSOC);

            // Merge and decode JSON payloads
            $allRows = array_merge($gstRows, $itrRows, $esevaiRows);
            foreach ($allRows as &$row) {
                if (!empty($row['documents_payload'])) {
                    $row['documents'] = is_string($row['documents_payload']) ? json_decode($row['documents_payload'], true) : $row['documents_payload'];
                } else {
                    $row['documents'] = [];
                }
            }

            $items = $allRows;
        } catch (\Throwable $e) {}

        Response::json([
            'status'       => 'success',
            'applications' => $items,
            'count'        => count($items)
        ]);
    }

    /**
     * Locks a pending application for review within the administrator's scope.
     *
     * @param array<string, mixed> $actor Authenticated reviewer claims.
     * @return array<string, mixed> Locked application and its canonical reference.
     */
    private function lockReviewApplication(PDO $pdo, array $actor, string $category, string $id): array {
        [$table, $reference] = match ($category) {
            'gst', 'gst_registration', 'gstr_filing' => ['gst_filings', 'arn'],
            'itr', 'itr_filing' => ['itr_filings', 'ack_number'],
            'esevai', 'pan', 'passport' => ['esevai_applications', 'id::text'],
            default => [null, null],
        };
        if (!$table) {
            $pdo->rollBack();
            Response::error('Invalid service category.', 422);
        }

        $scope = $actor['role'] === 'super_admin' ? '' : ' AND tenant_id = :tenant';
        $params = ['id' => $id];
        if ($scope !== '') {
            $params['tenant'] = $actor['tenant_id'] ?? null;
        }
        $stmt = $pdo->prepare("SELECT *, {$reference} AS service_reference
            FROM {$table} WHERE (id::text = :id OR {$reference} = :id){$scope} FOR UPDATE");
        $stmt->execute($params);
        $application = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$application || !in_array(strtoupper($application['status']), ['PENDING_APPROVAL', 'WAITING_VERIFICATION', 'PENDING', 'SUBMITTED'], true)) {
            $pdo->rollBack();
            Response::error('No pending application found for review.', 409);
        }

        return [$table, $application];
    }

    /**
     * 5. Approve Service Application with Verified Document Upload
     */
    public function approveServiceApplication(array $body): void {
        $actor = AuthMiddleware::authenticate();
        if (!in_array($actor['role'] ?? '', ['super_admin', 'admin', 'distributor'], true)) {
            Response::error('Only administrators can review service applications.', 403);
        }
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database unavailable.', 500);

        $approverId = $actor['sub'] ?? $actor['id'] ?? '';
        $appId      = Security::sanitizeString($body['application_id'] ?? '');
        $serviceCat = Security::sanitizeString($body['service_category'] ?? 'gst'); // gst | itr
        // Preserve raw Data URL / Cloud URL without HTML entity encoding corruption
        $verifiedUrl = trim($body['verified_doc_url'] ?? '');
        if (empty($verifiedUrl)) {
            $verifiedUrl = 'https://vault.infusetax.com/proofs/' . $appId . '_verified.pdf';
        }

        if (empty($appId)) {
            Response::error('Application ID is required.', 422);
        }

        try {
            $pdo->beginTransaction();

            [$table, $application] = $this->lockReviewApplication($pdo, $actor, $serviceCat, $appId);
            $stmt = $pdo->prepare("UPDATE {$table}
                SET status = 'APPROVED', approver_id = :aid, verified_doc_url = :url, approved_at = NOW()
                WHERE id = :id");
            $stmt->execute(['aid' => $approverId, 'url' => $verifiedUrl, 'id' => $application['id']]);

            \App\Models\Notification::create([
                'tenant_id' => $application['tenant_id'],
                'user_id'   => $application['operator_id'] ?? $application['customer_id'] ?? $application['retailer_id'],
                'title'     => "Application Approved (" . $appId . ")",
                'message'   => "Application (" . $appId . ") verified and certificate attached.",
                'type'      => "approval",
                'is_read'   => false,
            ]);

            $pdo->commit();

            // Delivery failures must not roll back an approved application.
            try {
                $filing = match ($table) {
                    'itr_filings' => ItrFiling::find($application['id']),
                    'gst_filings' => GstFiling::find($application['id']),
                    default => null,
                };
                if ($filing) {
                    $recipient = \App\Models\User::find($filing->retailer_id ?? $filing->operator_id);
                    \App\Services\WhatsAppService::sendServiceApprovedNotification(
                        filing: $filing,
                        recipient: $recipient,
                        serviceName: ($table === 'itr_filings' ? 'Income Tax Return' : 'GST Registration / Filing'),
                        verifiedDocUrl: $verifiedUrl
                    );
                }
            } catch (\Throwable $e) {}

            Response::json([
                'status'           => 'success',
                'message'          => 'Service application approved and verified document attached successfully.',
                'application_id'   => $appId,
                'approval_status'  => 'APPROVED',
                'verified_doc_url' => $verifiedUrl,
                'approved_at'      => date('c')
            ]);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to approve service application.', 500, ['details' => $e->getMessage()]);
        }
    }

    /**
     * 6. Reject Service Application with Mandatory Rejection Remarks & Float Refund
     */
    public function rejectServiceApplication(array $body): void {
        $actor = AuthMiddleware::authenticate();
        if (!in_array($actor['role'] ?? '', ['super_admin', 'admin', 'distributor'], true)) {
            Response::error('Only administrators can review service applications.', 403);
        }
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database unavailable.', 500);

        $approverId = $actor['sub'] ?? $actor['id'] ?? '';
        $appId      = Security::sanitizeString($body['application_id'] ?? '');
        $serviceCat = Security::sanitizeString($body['service_category'] ?? 'gst'); // gst | itr
        $rejectionRemarks = Security::sanitizeString($body['rejection_remarks'] ?? '');

        if (empty($appId)) {
            Response::error('Application ID is required.', 422);
        }

        if (empty($rejectionRemarks)) {
            Response::error('Rejection remarks are mandatory to explain required document corrections to operator.', 422);
        }

        try {
            $pdo->beginTransaction();

            [$table, $application] = $this->lockReviewApplication($pdo, $actor, $serviceCat, $appId);
            $refNumber = $application['service_reference'];
            $tenantId = $application['tenant_id'];
            $stmt = $pdo->prepare("UPDATE {$table}
                SET status = 'REJECTED', approver_id = :aid, rejection_remarks = :remarks, rejected_at = NOW()
                WHERE id = :id");
            $stmt->execute(['aid' => $approverId, 'remarks' => $rejectionRemarks, 'id' => $application['id']]);

            if (($application['filing_type'] ?? $application['optimal_regime'] ?? null) === 'MONTHLY_RETURN') {
                $documents = json_decode($application['documents_payload'] ?? '{}', true);
                $month = $documents['month'] ?? $application['tax_period'] ?? $application['bank_period'] ?? null;
                // Reopen the period only if no other return still covers these invoices.
                $reopen = $pdo->prepare("UPDATE customer_invoices SET status = 'UPLOADED', updated_at = NOW()
                    WHERE customer_id = :customer AND month = :month AND status = 'FILED'
                      AND NOT EXISTS (SELECT 1 FROM gst_filings WHERE operator_id = :customer
                          AND status <> 'REJECTED' AND (tax_period = :month OR documents_payload->>'month' = :month))
                      AND NOT EXISTS (SELECT 1 FROM itr_filings WHERE operator_id = :customer
                          AND status <> 'REJECTED' AND (bank_period = :month OR documents_payload->>'month' = :month))");
                $reopen->execute(['customer' => $application['operator_id'], 'month' => $month]);
            }

            // Monthly filings store the customer as an operator, but the ledger names the actual payer.
            $stmtDebit = $pdo->prepare("SELECT debit_user_id, amount FROM audit_ledger
                WHERE tenant_id = :tenant AND reference_id = :reference AND debit_user_id IS NOT NULL
                  AND action_type IN ('GST_REGISTRATION_DEBIT', 'IT_FILING_DEBIT', 'GSTR_FILING_DEBIT',
                      'MONTHLY_GST_RETURN', 'MONTHLY_IT_FILING', 'ESEVAI_APPLICATION_DEBIT')
                ORDER BY created_at LIMIT 1");
            $stmtDebit->execute(['tenant' => $tenantId, 'reference' => $refNumber]);
            $debit = $stmtDebit->fetch(PDO::FETCH_ASSOC);
            $feeToRefund = (float) ($debit['amount'] ?? 0);
            $userIdToRefund = $debit['debit_user_id'] ?? null;

            // Refund deducted fee back to submitter (Operator or Retailer)
            if ($userIdToRefund && $feeToRefund > 0) {
                $stmtW = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :uid FOR UPDATE");
                $stmtW->execute(['uid' => $userIdToRefund]);
                $balance = $stmtW->fetchColumn();
                if ($balance === false) {
                    throw new \RuntimeException('Wallet unavailable for the refund.');
                }
                $currBal = (float) $balance;
                $newBal  = $currBal + $feeToRefund;

                $stmtUp = $pdo->prepare("UPDATE wallets SET balance = :bal, updated_at = NOW() WHERE user_id = :uid");
                $stmtUp->execute(['bal' => $newBal, 'uid' => $userIdToRefund]);

                if (!AuditLedger::log(
                    tenantId: $tenantId ?? 'a0000000-0000-0000-0000-000000000001',
                    referenceId: "REFUND-{$refNumber}",
                    actorId: $approverId,
                    actionType: 'SERVICE_REJECTION_REFUND',
                    debitUserId: null,
                    creditUserId: $userIdToRefund,
                    amount: $feeToRefund,
                    balanceAfter: $newBal,
                    narration: "Rejection Refund for {$refNumber} - Reason: {$rejectionRemarks}"
                )) {
                    throw new \RuntimeException('Unable to record the wallet refund.');
                }
            }

            Notification::create([
                'tenant_id'    => $tenantId ?? 'a0000000-0000-0000-0000-000000000001',
                'title'        => "Application Rejected (" . $appId . ")",
                'message'      => "Application (" . $appId . ") rejected: " . $rejectionRemarks . ". Fee of ₹" . $feeToRefund . " refunded to wallet.",
                'category'     => "approval",
                'user_id'      => $userIdToRefund,
                'target_role'  => "all",
                'reference_id' => $appId,
            ]);

            $pdo->commit();

            Response::json([
                'status'            => 'success',
                'message'           => 'Service application rejected and shift float refunded.',
                'application_id'    => $appId,
                'approval_status'   => 'REJECTED',
                'rejection_remarks' => $rejectionRemarks,
                'refunded_amount'   => $feeToRefund,
                'rejected_at'       => date('c')
            ]);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to reject service application.', 500, ['details' => $e->getMessage()]);
        }
    }

    /**
     * 7. Recent Filings Table with User-Type Isolation (GST Registration, IT Filing, GSTR Filing)
     */
    public function getRecentFilings(): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        $filings = [];

        $role   = $actor['role'] ?? 'retailer';
        $userId = $actor['sub'] ?? $actor['id'] ?? null;

        if ($pdo && !empty($userId)) {
            try {
                if ($role === 'super_admin') {
                    $rows = $pdo->query("
                        SELECT g.id as uuid, g.arn as id, g.arn, g.trade_name as client, g.trade_name as client_name, 'gst' as service_category,
                               g.entity_type, g.pan, '' as mobile, '' as email,
                               CASE 
                                 WHEN g.entity_type LIKE '%GSTR%' THEN g.entity_type
                                 ELSE 'GST Registration'
                               END as service, 
                               g.portal_fee as amount, g.retailer_margin as margin, 
                               to_char(g.created_at, 'DD Mon YYYY, HH24:MI') as date, g.status,
                               g.documents_payload, g.verified_doc_url, g.rejection_remarks
                        FROM gst_filings g
                        UNION ALL
                        SELECT i.id as uuid, i.ack_number as id, i.ack_number as arn, i.client_name as client, i.client_name, 'itr' as service_category,
                               i.itr_form as entity_type, i.pan, COALESCE(i.mobile, '') as mobile, COALESCE(i.email, '') as email,
                               'Income Tax Return' as service,
                               i.portal_fee as amount, i.retailer_margin as margin,
                               to_char(i.created_at, 'DD Mon YYYY, HH24:MI') as date, i.status,
                               i.documents_payload, i.verified_doc_url, i.rejection_remarks
                        FROM itr_filings i
                        ORDER BY date DESC
                        LIMIT 50
                    ")->fetchAll(PDO::FETCH_ASSOC);
                } else if ($role === 'operator' || $role === 'customer' || $role === 'employee') {
                    $stmt = $pdo->prepare("
                        SELECT * FROM (
                            SELECT g.id as uuid, g.arn as id, g.arn, g.trade_name as client, g.trade_name as client_name, 'gst' as service_category,
                                   g.entity_type, g.pan, '' as mobile, '' as email,
                                   CASE 
                                     WHEN g.entity_type LIKE '%GSTR%' THEN g.entity_type
                                     ELSE 'GST Registration'
                                   END as service, 
                                   NULL as amount, NULL as margin, 
                                   to_char(g.created_at, 'DD Mon YYYY, HH24:MI') as date, g.status,
                                   g.documents_payload, g.verified_doc_url, g.rejection_remarks,
                                   g.created_at
                            FROM gst_filings g
                            WHERE g.operator_id = :uid OR g.retailer_id = :uid 
                               OR g.pan = (SELECT income_tax_login_id FROM users WHERE id = :uid)
                               OR g.trade_name = (SELECT full_name FROM users WHERE id = :uid)
                            UNION ALL
                            SELECT i.id as uuid, i.ack_number as id, i.ack_number as arn, i.client_name as client, i.client_name, 'itr' as service_category,
                                   i.itr_form as entity_type, i.pan, COALESCE(i.mobile, '') as mobile, COALESCE(i.email, '') as email,
                                   'Income Tax Return' as service,
                                   NULL as amount, NULL as margin,
                                   to_char(i.created_at, 'DD Mon YYYY, HH24:MI') as date, i.status,
                                   i.documents_payload, i.verified_doc_url, i.rejection_remarks,
                                   i.created_at
                            FROM itr_filings i
                            WHERE i.operator_id = :uid OR i.retailer_id = :uid
                               OR i.pan = (SELECT income_tax_login_id FROM users WHERE id = :uid)
                               OR i.client_name = (SELECT full_name FROM users WHERE id = :uid)
                        ) sub
                        ORDER BY created_at DESC
                        LIMIT 50
                    ");
                    $stmt->execute(['uid' => $userId]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                } else {
                    $stmt = $pdo->prepare("
                        SELECT * FROM (
                            SELECT g.id as uuid, g.arn as id, g.arn, g.trade_name as client, g.trade_name as client_name, 'gst' as service_category,
                                   g.entity_type, g.pan, '' as mobile, '' as email,
                                   CASE 
                                     WHEN g.entity_type LIKE '%GSTR%' THEN g.entity_type
                                     ELSE 'GST Registration'
                                   END as service, 
                                   g.portal_fee as amount, g.retailer_margin as margin, 
                                   to_char(g.created_at, 'DD Mon YYYY, HH24:MI') as date, g.status,
                                   g.documents_payload, g.verified_doc_url, g.rejection_remarks,
                                   g.created_at
                            FROM gst_filings g
                            WHERE g.retailer_id = ? OR g.retailer_id IN (SELECT id FROM users WHERE parent_id = ?) OR g.operator_id IN (SELECT id FROM users WHERE parent_id = ?)
                            UNION ALL
                            SELECT i.id as uuid, i.ack_number as id, i.ack_number as arn, i.client_name as client, i.client_name, 'itr' as service_category,
                                   i.itr_form as entity_type, i.pan, COALESCE(i.mobile, '') as mobile, COALESCE(i.email, '') as email,
                                   'Income Tax Return' as service,
                                   i.portal_fee as amount, i.retailer_margin as margin,
                                   to_char(i.created_at, 'DD Mon YYYY, HH24:MI') as date, i.status,
                                   i.documents_payload, i.verified_doc_url, i.rejection_remarks,
                                   i.created_at
                            FROM itr_filings i
                            WHERE i.retailer_id = ? OR i.retailer_id IN (SELECT id FROM users WHERE parent_id = ?) OR i.operator_id IN (SELECT id FROM users WHERE parent_id = ?)
                        ) sub
                        ORDER BY created_at DESC
                        LIMIT 50
                    ");
                    $stmt->execute([$userId, $userId, $userId, $userId, $userId, $userId]);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }

                if (!empty($rows)) {
                    foreach ($rows as &$row) {
                        if (!empty($row['documents_payload'])) {
                            $row['documents'] = is_string($row['documents_payload']) ? json_decode($row['documents_payload'], true) : $row['documents_payload'];
                        } else {
                            $row['documents'] = [];
                        }
                    }
                    $filings = $rows;
                }
            } catch (\Throwable $e) {}
        }

        Response::json([
            'status'  => 'success',
            'filings' => $filings,
            'count'   => count($filings)
        ]);
    }

    /**
     * Submit an E-Sevai Application (Income, Nativity, Community, etc.)
     */
    public function submitEsevaiApplication(array $body): void {
        $actor = AuthMiddleware::authenticate();
        if (!in_array($actor['role'] ?? '', ['retailer', 'operator', 'employee'], true)) {
            Response::error('Only counter staff can submit this service.', 403);
        }
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $retailerId = $actor['sub'] ?? $actor['id'] ?? '';
        $tenantId   = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';

        $serviceType   = Security::sanitizeString($body['service_type'] ?? 'income');
        $applicantName = Security::sanitizeString($body['applicant_name'] ?? $body['name'] ?? '');
        $mobile        = Security::sanitizeString($body['mobile'] ?? '');
        $customerId    = !empty($body['customer_id']) ? Security::sanitizeString($body['customer_id']) : null;
        $documents     = isset($body['documents']) ? (is_array($body['documents']) ? json_encode($body['documents']) : $body['documents']) : '{}';

        if (empty($applicantName) || empty($mobile)) {
            Response::error('Applicant name and mobile number are required.', 422);
        }

        [$serviceKey, $defaultFee] = match (true) {
            str_starts_with($serviceType, 'pan_') => ['pan_card', 85.00],
            str_starts_with($serviceType, 'passport_') => ['passport_seva', 220.00],
            default => ['esevai', 60.00],
        };
        $fee = self::getServiceRate($pdo, $tenantId, $serviceKey, $defaultFee);

        try {
            $pdo->beginTransaction();
            $wallet = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :id FOR UPDATE");
            $wallet->execute(['id' => $retailerId]);
            $balance = $wallet->fetchColumn();
            if ($balance === false || (float) $balance < $fee) {
                $pdo->rollBack();
                Response::error('Insufficient wallet balance. Please top up before applying.', 422);
            }

            $stmt = $pdo->prepare("
                INSERT INTO esevai_applications
                    (tenant_id, retailer_id, customer_id, service_type, applicant_name, mobile, status, documents_payload, portal_fee)
                VALUES (:tid, :rid, :cid, :stype, :name, :mob, 'PENDING_APPROVAL', :docs, :fee)
                RETURNING id, service_type, applicant_name, mobile, status, created_at");
            $stmt->execute([
                'tid' => $tenantId, 'rid' => $retailerId, 'cid' => $customerId,
                'stype' => $serviceType, 'name' => $applicantName, 'mob' => $mobile,
                'docs' => $documents, 'fee' => $fee,
            ]);
            $application = $stmt->fetch(PDO::FETCH_ASSOC);
            $newBalance = (float) $balance - $fee;
            $update = $pdo->prepare("UPDATE wallets SET balance = :balance, updated_at = NOW() WHERE user_id = :id");
            $update->execute(['balance' => $newBalance, 'id' => $retailerId]);
            if (!AuditLedger::log($tenantId, $application['id'], $retailerId, 'ESEVAI_APPLICATION_DEBIT',
                    debitUserId: $retailerId, amount: $fee, balanceAfter: $newBalance)) {
                throw new \RuntimeException('Unable to record wallet debit.');
            }
            $pdo->commit();

            Response::json([
                'status' => 'success',
                'message' => 'Application submitted for administrative review.',
                'application' => $application,
                'debit_amount' => $fee,
                'new_wallet_bal' => $newBalance,
            ], 201);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to submit E-Sevai application.', 500);
        }
    }

    /**
     * Get list of E-Sevai applications.
     */
    public function getEsevaiList(): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $userId = $actor['sub'] ?? $actor['id'] ?? '';
        $role   = $actor['role'] ?? 'retailer';

        try {
            if ($role === 'super_admin' || $role === 'admin' || $role === 'distributor') {
                $stmt = $pdo->prepare("
                    SELECT e.*, u.full_name as retailer_name, c.full_name as customer_name
                    FROM esevai_applications e
                    LEFT JOIN users u ON e.retailer_id = u.id
                    LEFT JOIN users c ON e.customer_id = c.id
                    ORDER BY e.created_at DESC
                    LIMIT 100
                ");
                $stmt->execute();
            } else {
                $stmt = $pdo->prepare("
                    SELECT e.*, c.full_name as customer_name
                    FROM esevai_applications e
                    LEFT JOIN users c ON e.customer_id = c.id
                    WHERE e.retailer_id = :uid OR e.customer_id = :uid
                    ORDER BY e.created_at DESC
                    LIMIT 100
                ");
                $stmt->execute(['uid' => $userId]);
            }
            $applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

            Response::json([
                'status'       => 'success',
                'applications' => $applications,
                'count'        => count($applications)
            ]);
        } catch (\Throwable $e) {
            Response::error('Failed to fetch E-Sevai list: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Returns the months covered by active filings for the signed-in customer.
     *
     * @return void
     */
    public function getLockedInvoiceMonths(): void {
        $actor = AuthMiddleware::authenticate();
        if (!in_array($actor['role'] ?? '', ['customer', 'operator', 'employee'], true)) {
            Response::error('Customer access required.', 403);
        }
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        try {
            $stmt = $pdo->prepare("
                SELECT DISTINCT periods.month
                FROM (
                    SELECT tax_period AS period, documents_payload->>'month' AS document_month
                    FROM gst_filings
                    WHERE status <> 'REJECTED' AND (operator_id = :id OR (
                        operator_id IS NULL AND tenant_id = :tenant
                        AND trade_name = (SELECT full_name FROM users WHERE id = :id)
                    ))
                    UNION ALL
                    SELECT bank_period, documents_payload->>'month'
                    FROM itr_filings
                    WHERE status <> 'REJECTED' AND (operator_id = :id OR (
                        operator_id IS NULL AND tenant_id = :tenant
                        AND client_name = (SELECT full_name FROM users WHERE id = :id)
                    ))
                ) AS filings
                CROSS JOIN LATERAL (VALUES (filings.period), (filings.document_month)) AS periods(month)
                WHERE periods.month ~ '^[0-9]{4}-(0[1-9]|1[0-2])$'
                ORDER BY periods.month
            ");
            $stmt->execute(['id' => $actor['sub'], 'tenant' => $actor['tenant_id'] ?? null]);
            Response::json(['status' => 'success', 'locked_months' => $stmt->fetchAll(PDO::FETCH_COLUMN)]);
        } catch (\Throwable $e) {
            Response::error('Unable to load available invoice months.', 500);
        }
    }

    /**
     * Lists invoices for a month and returns the matching filing.
     *
     * Retailer clients may select the GST or income tax filing independently.
     *
     * @return void
     */
    public function getCustomerInvoices(): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $userId = $actor['sub'] ?? $actor['id'] ?? '';
        $role   = $actor['role'] ?? 'customer';
        $month  = Security::sanitizeString($_GET['month'] ?? date('Y-m'));

        $filingService = $_GET['filing_service'] ?? null;
        // SECURITY FIX: Accept only the two supported services on the retailer's own tenant.
        if ($filingService !== null && (!in_array($filingService, ['gst', 'itr'], true) || $role !== 'retailer')) {
            Response::error('Invalid filing service for this request.', 422);
        }

        $monthClause = "";
        $monthParams = [];
        if (!empty($month) && $month !== 'all') {
            $monthClause = "AND (ci.month = :m OR to_char(ci.invoice_date, 'YYYY-MM') = :m)";
            $monthParams = ['m' => $month];
        }

        try {
            $isCustomer = in_array($role, ['customer', 'operator', 'employee']);
            $targetCustomerId = $isCustomer ? $userId : Security::sanitizeString($_GET['customer_id'] ?? '');

            if ($isCustomer) {
                $stmt = $pdo->prepare("
                    SELECT id, tenant_id, customer_id, retailer_id, month, 
                           invoice_date, invoice_number, invoice_title, 
                           file_url, file_name, status, notes, created_at
                    FROM customer_invoices ci
                    WHERE ci.customer_id = :cid {$monthClause}
                    ORDER BY ci.invoice_date DESC, ci.created_at DESC
                ");
                $stmt->execute(array_merge(['cid' => $targetCustomerId], $monthParams));
                $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

                // Check if filing exists for this customer & month (Check GST filing first, then ITR)
                $stmtFiling = $pdo->prepare("
                    SELECT id, arn as ack_number, arn, status, COALESCE(tax_period, documents_payload->>'month') as bank_period, verified_doc_url, rejection_remarks, created_at, approved_at
                    FROM gst_filings
                    WHERE (operator_id = :cid OR retailer_id = :cid OR trade_name = (SELECT full_name FROM users WHERE id = :cid))
                      AND (tax_period = :m OR documents_payload->>'month' = :m)
                    ORDER BY created_at DESC LIMIT 1
                ");
                $stmtFiling->execute(['cid' => $targetCustomerId, 'm' => ($month === 'all' ? date('Y-m') : $month)]);
                $filing = $stmtFiling->fetch(PDO::FETCH_ASSOC) ?: null;

                if (!$filing) {
                    $stmtFilingItr = $pdo->prepare("
                        SELECT id, ack_number, status, bank_period, verified_doc_url, rejection_remarks, created_at, approved_at
                        FROM itr_filings
                        WHERE (operator_id = :cid OR client_name = (SELECT full_name FROM users WHERE id = :cid))
                          AND (bank_period = :m OR documents_payload->>'month' = :m)
                        ORDER BY created_at DESC LIMIT 1
                    ");
                    $stmtFilingItr->execute(['cid' => $targetCustomerId, 'm' => ($month === 'all' ? date('Y-m') : $month)]);
                    $filing = $stmtFilingItr->fetch(PDO::FETCH_ASSOC) ?: null;
                }

                Response::json([
                    'status'   => 'success',
                    'month'    => $month,
                    'invoices' => $invoices,
                    'count'    => count($invoices),
                    'filing'   => $filing
                ]);
            } else {
                // Retailer, Admin, or Super Admin view
                if ($filingService !== null) {
                    $scope = $pdo->prepare("SELECT 1 FROM users WHERE id::text = :cid AND tenant_id = :tenant AND role = 'customer'");
                    $scope->execute(['cid' => $targetCustomerId, 'tenant' => $actor['tenant_id'] ?? null]);
                    if (!$scope->fetchColumn()) {
                        Response::error('Customer not found.', 404);
                    }
                }
                if (!empty($targetCustomerId)) {
                    $stmt = $pdo->prepare("
                        SELECT ci.*, u.full_name as customer_name, u.email as customer_email, u.mobile as customer_mobile
                        FROM customer_invoices ci
                        LEFT JOIN users u ON ci.customer_id = u.id
                        WHERE ci.customer_id = :cid {$monthClause}
                        ORDER BY ci.invoice_date DESC, ci.created_at DESC
                    ");
                    $stmt->execute(array_merge(['cid' => $targetCustomerId], $monthParams));
                } else if ($role === 'super_admin' || $role === 'admin' || $role === 'distributor') {
                    $stmt = $pdo->prepare("
                        SELECT ci.*, u.full_name as customer_name, r.full_name as retailer_name
                        FROM customer_invoices ci
                        LEFT JOIN users u ON ci.customer_id = u.id
                        LEFT JOIN users r ON ci.retailer_id = r.id
                        WHERE 1=1 {$monthClause}
                        ORDER BY ci.invoice_date DESC, ci.created_at DESC
                        LIMIT 100
                    ");
                    $stmt->execute($monthParams);
                } else {
                    // Retailer looking at all their customers' invoices for that month
                    $stmt = $pdo->prepare("
                        SELECT ci.*, u.full_name as customer_name
                        FROM customer_invoices ci
                        LEFT JOIN users u ON ci.customer_id = u.id
                        WHERE (ci.retailer_id = :rid OR u.parent_id = :rid) {$monthClause}
                        ORDER BY ci.invoice_date DESC, ci.created_at DESC
                    ");
                    $stmt->execute(array_merge(['rid' => $userId], $monthParams));
                }
                $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $filing = null;
                if (!empty($targetCustomerId)) {
                    $filingMonth = $month === 'all' ? date('Y-m') : $month;
                    $filingParams = ['cid' => $targetCustomerId, 'm' => $filingMonth];
                    // DOC: A mobile GST or IT desk checks its own filing when both share a period.
                    if ($filingService !== 'itr') {
                        $stmtFiling = $pdo->prepare("
                            SELECT id, arn as ack_number, arn, status, COALESCE(tax_period, documents_payload->>'month') as bank_period, portal_fee, verified_doc_url, rejection_remarks, created_at, approved_at
                            FROM gst_filings
                            WHERE (operator_id = :cid OR (operator_id IS NULL
                                AND tenant_id = (SELECT tenant_id FROM users WHERE id = :cid)
                                AND trade_name = (SELECT full_name FROM users WHERE id = :cid)))
                              AND (tax_period = :m OR documents_payload->>'month' = :m)
                            ORDER BY created_at DESC LIMIT 1
                        ");
                        $stmtFiling->execute($filingParams);
                        $filing = $stmtFiling->fetch(PDO::FETCH_ASSOC) ?: null;
                    }

                    if (!$filing && $filingService !== 'gst') {
                        $stmtFilingItr = $pdo->prepare("
                            SELECT id, ack_number, status, bank_period, portal_fee, verified_doc_url, rejection_remarks, created_at, approved_at
                            FROM itr_filings
                            WHERE (operator_id = :cid OR (
                                operator_id IS NULL
                                AND tenant_id = (SELECT tenant_id FROM users WHERE id = :cid)
                                AND client_name = (SELECT full_name FROM users WHERE id = :cid)
                            ))
                              AND (bank_period = :m OR documents_payload->>'month' = :m)
                            ORDER BY created_at DESC LIMIT 1
                        ");
                        $stmtFilingItr->execute($filingParams);
                        $filing = $stmtFilingItr->fetch(PDO::FETCH_ASSOC) ?: null;
                    }
                }

                Response::json([
                    'status'   => 'success',
                    'month'    => $month,
                    'invoices' => $invoices,
                    'count'    => count($invoices),
                    'filing'   => $filing
                ]);
            }
        } catch (\Throwable $e) {
            Response::error('Failed to fetch customer invoices: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Uploads a daily invoice to its billing month while that period is open.
     *
     * @param array<string, mixed> $body Invoice details and optional selected month.
     * @return void
     */
    public function uploadCustomerInvoice(array $body): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $userId   = $actor['sub'] ?? $actor['id'] ?? '';
        $role     = $actor['role'] ?? 'customer';
        $tenantId = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';

        $isCustomer = in_array($role, ['customer', 'operator', 'employee']);

        if ($isCustomer) {
            $customerId = $userId;
            $stmtP = $pdo->prepare("SELECT parent_id, tenant_id FROM users WHERE id = :id");
            $stmtP->execute(['id' => $userId]);
            $uRow = $stmtP->fetch(PDO::FETCH_ASSOC);
            $retailerId = $uRow['parent_id'] ?? null;
            if (!empty($uRow['tenant_id'])) $tenantId = $uRow['tenant_id'];

            if (empty($retailerId)) {
                $stmtDef = $pdo->prepare("SELECT id FROM users WHERE role = 'retailer' AND tenant_id = :tid LIMIT 1");
                $stmtDef->execute(['tid' => $tenantId]);
                $retailerId = $stmtDef->fetchColumn() ?: null;
                if (!$retailerId) {
                    $stmtDef2 = $pdo->prepare("SELECT id FROM users WHERE role = 'retailer' LIMIT 1");
                    $stmtDef2->execute();
                    $retailerId = $stmtDef2->fetchColumn() ?: null;
                }
            }
        } else {
            $customerId = Security::sanitizeString($body['customer_id'] ?? '');
            $retailerId = $userId;
            if (empty($customerId)) {
                Response::error('Please select a customer to attach invoice.', 422);
            }
        }

        $invoiceDate = $body['invoice_date'] ?? date('Y-m-d');
        $parsedDate = is_string($invoiceDate) && preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $invoiceDate)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $invoiceDate)
            : false;
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $invoiceDate) {
            Response::error('Enter a valid invoice date.', 422);
        }

        // Check the lock against the bill date so a different selected month cannot bypass it.
        $month = $parsedDate->format('Y-m');
        $selectedMonth = $body['month'] ?? '';
        if ($selectedMonth !== '' && $selectedMonth !== 'all' && $selectedMonth !== $month) {
            Response::error('Invoice date must be within the selected month.', 422);
        }
        $invoiceTitle  = Security::sanitizeString($body['invoice_title'] ?? $body['title'] ?? 'Daily Business Invoice');
        $invoiceNumber = Security::sanitizeString($body['invoice_number'] ?? ('INV-' . date('d') . rand(100, 999)));
        $fileUrl       = trim($body['file_url'] ?? $body['data_url'] ?? '');
        $fileName      = Security::sanitizeString($body['file_name'] ?? 'invoice_slip.pdf');
        $amount        = floatval($body['amount'] ?? 0.00);
        $notes         = Security::sanitizeString($body['notes'] ?? '');

        if (empty($fileUrl)) {
            Response::error('Invoice document file or scan is required.', 422);
        }

        // Validation: Verify if month is already submitted/filed for this customer
        $stmtCheck = $pdo->prepare("
            SELECT id, status, arn as ack_number, 'gst' as source FROM gst_filings 
            WHERE (operator_id = :cid OR (operator_id IS NULL AND tenant_id = :tenant AND trade_name = (SELECT full_name FROM users WHERE id = :cid)))
              AND (tax_period = :m OR documents_payload->>'month' = :m)
              AND status != 'REJECTED'
            ORDER BY created_at DESC LIMIT 1
        ");
        $stmtCheck->execute(['cid' => $customerId, 'm' => $month, 'tenant' => $tenantId]);
        $existingFiling = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if (!$existingFiling) {
            $stmtCheckItr = $pdo->prepare("
                SELECT id, status, ack_number, 'itr' as source FROM itr_filings 
                WHERE (operator_id = :cid OR (operator_id IS NULL AND tenant_id = :tenant AND client_name = (SELECT full_name FROM users WHERE id = :cid)))
                  AND (bank_period = :m OR documents_payload->>'month' = :m)
                  AND status != 'REJECTED'
                ORDER BY created_at DESC LIMIT 1
            ");
            $stmtCheckItr->execute(['cid' => $customerId, 'm' => $month, 'tenant' => $tenantId]);
            $existingFiling = $stmtCheckItr->fetch(PDO::FETCH_ASSOC);
        }

        if ($existingFiling) {
            Response::error("Monthly GST/Tax return for {$month} has already been submitted (Status: {$existingFiling['status']}, Ack: {$existingFiling['ack_number']}). Daily invoices cannot be added for a submitted month.", 422);
        }

        try {
            $stmt = $pdo->prepare("
                INSERT INTO customer_invoices 
                (tenant_id, customer_id, retailer_id, month, invoice_date, invoice_number, invoice_title, amount, file_url, file_name, status, notes, created_at, updated_at)
                VALUES 
                (:tid, :cid, :rid, :m, :idate, :inumber, :ititle, :amt, :furl, :fname, 'UPLOADED', :notes, NOW(), NOW())
                RETURNING *
            ");
            $stmt->execute([
                'tid'     => $tenantId,
                'cid'     => $customerId,
                'rid'     => $retailerId,
                'm'       => $month,
                'idate'   => $invoiceDate,
                'inumber' => $invoiceNumber,
                'ititle'  => $invoiceTitle,
                'amt'     => $amount,
                'furl'    => $fileUrl,
                'fname'   => $fileName,
                'notes'   => $notes
            ]);
            $created = $stmt->fetch(PDO::FETCH_ASSOC);

            Response::json([
                'status'  => 'success',
                'message' => 'Invoice uploaded successfully for month ' . $month,
                'invoice' => $created
            ], 201);
        } catch (\Throwable $e) {
            Response::error('Failed to upload customer invoice: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Delete an unfiled customer invoice.
     */
    public function deleteCustomerInvoice(array $body): void {
        $actor = AuthMiddleware::authenticate();
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $userId = $actor['sub'] ?? $actor['id'] ?? '';
        $role   = $actor['role'] ?? 'customer';
        $id     = Security::sanitizeString($body['id'] ?? $body['invoice_id'] ?? '');

        if (empty($id)) {
            Response::error('Invoice ID is required.', 422);
        }

        try {
            // Check invoice status and month
            $stmtInv = $pdo->prepare("SELECT id, customer_id, month, status FROM customer_invoices WHERE id = :id");
            $stmtInv->execute(['id' => $id]);
            $targetInv = $stmtInv->fetch(PDO::FETCH_ASSOC);
            if (!$targetInv) {
                Response::error('Invoice not found.', 404);
            }
            if ($targetInv['status'] === 'FILED') {
                Response::error('This invoice has already been compiled into a submitted return and cannot be deleted.', 422);
            }

            // Also verify if the month has an active return filing
            $invMonth = $targetInv['month'];
            $invCid   = $targetInv['customer_id'];
            $stmtCheck = $pdo->prepare("
                SELECT id, status, arn as ack_number FROM gst_filings 
                WHERE (operator_id = :cid OR trade_name = (SELECT full_name FROM users WHERE id = :cid))
                  AND (tax_period = :m OR documents_payload->>'month' = :m)
                  AND status != 'REJECTED'
                LIMIT 1
            ");
            $stmtCheck->execute(['cid' => $invCid, 'm' => $invMonth]);
            if ($stmtCheck->fetchColumn()) {
                Response::error("Monthly return for {$invMonth} has already been submitted. Invoices cannot be removed.", 422);
            }

            if ($role === 'super_admin') {
                $stmt = $pdo->prepare("DELETE FROM customer_invoices WHERE id = :id");
                $stmt->execute(['id' => $id]);
            } else {
                $stmt = $pdo->prepare("DELETE FROM customer_invoices WHERE id = :id AND (customer_id = :uid OR retailer_id = :uid) AND status = 'UPLOADED'");
                $stmt->execute(['id' => $id, 'uid' => $userId]);
            }

            Response::json([
                'status'  => 'success',
                'message' => 'Invoice removed successfully.'
            ]);
        } catch (\Throwable $e) {
            Response::error('Failed to delete invoice: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Retailer submits compiled Monthly GST Return (GSTR-1 / GSTR-3B) for a customer.
     * Deducts gstr_filing service fee from retailer wallet, creates GST filing for Admin verification.
     */
    public function submitMonthlyGstFiling(array $body): void {
        $actor = AuthMiddleware::authenticate();
        if (!in_array($actor['role'] ?? '', ['retailer', 'operator', 'employee'], true)) {
            Response::error('Only counter staff can submit this service.', 403);
        }
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $retailerId = $actor['sub'] ?? $actor['id'] ?? '';
        $tenantId   = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';
        $customerId = Security::sanitizeString($body['customer_id'] ?? '');
        $month      = Security::sanitizeString($body['month'] ?? date('Y-m'));
        $returnType = Security::sanitizeString($body['return_type'] ?? 'GSTR-3B');
        $gstin      = Security::sanitizeString($body['gstin'] ?? '');
        $taxableAmt = floatval($body['taxable_amount'] ?? 0.00);
        $taxLiab    = floatval($body['tax_liability'] ?? 0.00);
        $itcClaim   = floatval($body['itc_claim'] ?? 0.00);
        $notes      = Security::sanitizeString($body['notes'] ?? 'Monthly GST return submitted with compiled customer invoices.');

        if (empty($customerId)) {
            Response::error('Target customer is required for monthly GST return filing.', 422);
        }

        if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month)) {
            Response::error('Enter a valid filing month.', 422);
        }

        try {
            $pdo->beginTransaction();

            // 1. Fetch customer details
            $stmtC = $pdo->prepare("SELECT id, full_name, email, mobile, income_tax_login_id, user_code, tenant_id FROM users WHERE id = :cid AND tenant_id = :tenant AND role = 'customer' FOR UPDATE");
            $stmtC->execute(['cid' => $customerId, 'tenant' => $tenantId]);
            $customer = $stmtC->fetch(PDO::FETCH_ASSOC);

            if (!$customer) {
                $pdo->rollBack();
                Response::error('Customer not found.', 404);
            }

            $existing = $pdo->prepare("SELECT 1 FROM gst_filings
                WHERE operator_id = :customer AND status <> 'REJECTED'
                  AND (tax_period = :month OR documents_payload->>'month' = :month)
                LIMIT 1");
            $existing->execute(['customer' => $customerId, 'month' => $month]);
            if ($existing->fetchColumn()) {
                $pdo->rollBack();
                Response::error('This customer already has a return for the selected month.', 409);
            }

            // 2. Fetch invoices for this customer & month
            $stmtInv = $pdo->prepare("SELECT id, invoice_date, invoice_number, invoice_title, amount, file_url, file_name FROM customer_invoices WHERE customer_id = :cid AND month = :m");
            $stmtInv->execute(['cid' => $customerId, 'm' => $month]);
            $invoices = $stmtInv->fetchAll(PDO::FETCH_ASSOC);

            // 3. Get Super Admin configured service fee for GSTR filing
            $portalFee = self::getServiceRate($pdo, $tenantId, 'gstr_filing', 350.00);

            // 4. Check retailer wallet balance
            $stmtW = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :rid FOR UPDATE");
            $stmtW->execute(['rid' => $retailerId]);
            $currBal = floatval($stmtW->fetchColumn() ?: 0.00);

            if ($currBal < $portalFee) {
                $pdo->rollBack();
                Response::error("Insufficient wallet balance (₹" . number_format($currBal, 2) . "). Required service fee for Monthly GST Return Filing is ₹" . number_format($portalFee, 2) . ". Please top up wallet.", 422);
            }

            // 5. Debit retailer wallet
            $newBalance = $currBal - $portalFee;
            $stmtUpW = $pdo->prepare("UPDATE wallets SET balance = :bal, updated_at = NOW() WHERE user_id = :rid");
            $stmtUpW->execute(['bal' => $newBalance, 'rid' => $retailerId]);

            // 6. Record audit ledger
            $arn = 'GST' . date('Ym') . rand(100000, 999999);
            $pan = !empty($customer['income_tax_login_id']) ? strtoupper(substr($customer['income_tax_login_id'], 0, 10)) : 
                   (!empty($gstin) ? strtoupper(substr($gstin, 2, 10)) : 'GSTPENDING');

            $stmtLedger = $pdo->prepare("
                INSERT INTO audit_ledger (tenant_id, reference_id, actor_id, action_type, debit_user_id, credit_user_id, amount, balance_after, narration, created_at)
                VALUES (:tid, :ref, :actor, 'MONTHLY_GST_RETURN', :debit, NULL, :amt, :after, :narr, NOW())
            ");
            $stmtLedger->execute([
                'tid'   => $tenantId,
                'ref'   => $arn,
                'actor' => $retailerId,
                'debit' => $retailerId,
                'amt'   => $portalFee,
                'after' => $newBalance,
                'narr'  => "Monthly GST Return ({$returnType}) - " . $customer['full_name'] . " (" . $month . ")"
            ]);

            // 7. Insert GST filing record
            $docsPayload = json_encode([
                'month'          => $month,
                'return_type'    => $returnType,
                'gstin'          => $gstin ?: ($customer['user_code'] ?? $customer['income_tax_login_id'] ?? ''),
                'taxable_amount' => $taxableAmt,
                'tax_liability'  => $taxLiab,
                'itc_claim'      => $itcClaim,
                'invoices_count' => count($invoices),
                'invoices'       => $invoices,
                'notes'          => $notes,
                'submitted_by'   => $actor['name'] ?? 'Retailer'
            ]);

            $stmtFiling = $pdo->prepare("
                INSERT INTO gst_filings 
                (tenant_id, retailer_id, operator_id, arn, trade_name, legal_name, entity_type, pan, state, filing_type, tax_period, status, documents_payload, portal_fee, retailer_margin, created_at)
                VALUES 
                (:tid, :rid, :oid, :arn, :trade, :legal, :entity, :pan, 'Tamil Nadu', 'MONTHLY_RETURN', :tperiod, 'PENDING_APPROVAL', :docs, :fee, 0.00, NOW())
                RETURNING *
            ");
            $stmtFiling->execute([
                'tid'     => $tenantId,
                'rid'     => $retailerId,
                'oid'     => $customerId,
                'arn'     => $arn,
                'trade'   => $customer['full_name'],
                'legal'   => $customer['full_name'],
                'entity'  => $returnType,
                'pan'     => $pan,
                'tperiod' => $month,
                'docs'    => $docsPayload,
                'fee'     => $portalFee
            ]);
            $filing = $stmtFiling->fetch(PDO::FETCH_ASSOC);

            // 8. Mark customer invoices as FILED
            $stmtMark = $pdo->prepare("UPDATE customer_invoices SET status = 'FILED', updated_at = NOW() WHERE customer_id = :cid AND month = :m");
            $stmtMark->execute(['cid' => $customerId, 'm' => $month]);

            // 9. Notify Admin & Super Admin
            \App\Models\Notification::create([
                'tenant_id' => $tenantId,
                'title'     => "New Monthly GST Return: " . $customer['full_name'] . " (" . $month . ")",
                'message'   => "Retailer submitted monthly {$returnType} return with " . count($invoices) . " attached invoices. Wallet deducted ₹" . number_format($portalFee, 2) . ". Ready for verification.",
                'type'      => "filing",
                'is_read'   => false,
            ]);

            $pdo->commit();

            Response::json([
                'status'     => 'success',
                'message'    => "✓ Monthly GST Return ({$returnType}) for {$customer['full_name']} ({$month}) submitted successfully! ₹" . number_format($portalFee, 2) . " deducted from wallet.",
                'filing_id'  => $filing['id'] ?? $arn,
                'ack_number' => $arn,
                'arn'        => $arn,
                'filing_status' => 'PENDING_APPROVAL',
                'balance'    => $newBalance
            ], 201);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to submit monthly GST return: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Retailer submits compiled Monthly IT Filing for a customer.
     * Deducts service fee from retailer wallet, creates ITR filing for Admin verification.
     */
    public function submitMonthlyItFiling(array $body): void {
        $actor = AuthMiddleware::authenticate();
        if (!in_array($actor['role'] ?? '', ['retailer', 'operator', 'employee'], true)) {
            Response::error('Only counter staff can submit this service.', 403);
        }
        $pdo = Database::getConnection();
        if (!$pdo) Response::error('Database connection unavailable.', 500);

        $retailerId = $actor['sub'] ?? $actor['id'] ?? '';
        $tenantId   = $actor['tenant_id'] ?? 'a0000000-0000-0000-0000-000000000001';
        $customerId = Security::sanitizeString($body['customer_id'] ?? '');
        $month      = Security::sanitizeString($body['month'] ?? date('Y-m'));
        $notes      = Security::sanitizeString($body['notes'] ?? 'Monthly IT return submitted with compiled invoices.');

        if (empty($customerId)) {
            Response::error('Target customer is required for monthly IT filing.', 422);
        }

        if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month)) {
            Response::error('Enter a valid filing month.', 422);
        }

        try {
            $pdo->beginTransaction();

            // 1. Fetch customer details
            $stmtC = $pdo->prepare("SELECT id, full_name, email, mobile, income_tax_login_id, user_code, tenant_id FROM users WHERE id = :cid AND tenant_id = :tenant AND role = 'customer' FOR UPDATE");
            $stmtC->execute(['cid' => $customerId, 'tenant' => $tenantId]);
            $customer = $stmtC->fetch(PDO::FETCH_ASSOC);

            if (!$customer) {
                $pdo->rollBack();
                Response::error('Customer not found.', 404);
            }

            $existing = $pdo->prepare("SELECT 1 FROM itr_filings
                WHERE operator_id = :customer AND status <> 'REJECTED'
                  AND (bank_period = :month OR documents_payload->>'month' = :month)
                LIMIT 1");
            $existing->execute(['customer' => $customerId, 'month' => $month]);
            if ($existing->fetchColumn()) {
                $pdo->rollBack();
                Response::error('This customer already has a return for the selected month.', 409);
            }

            // 2. Fetch invoices for this customer & month
            $stmtInv = $pdo->prepare("SELECT id, invoice_date, invoice_number, invoice_title, amount, file_url, file_name FROM customer_invoices WHERE customer_id = :cid AND month = :m");
            $stmtInv->execute(['cid' => $customerId, 'm' => $month]);
            $invoices = $stmtInv->fetchAll(PDO::FETCH_ASSOC);

            // 3. Get Super Admin configured service fee for ITR filing
            $portalFee = self::getServiceRate($pdo, $tenantId, 'itr_filing', 550.00);

            // 4. Check retailer wallet balance
            $stmtW = $pdo->prepare("SELECT balance FROM wallets WHERE user_id = :rid FOR UPDATE");
            $stmtW->execute(['rid' => $retailerId]);
            $currBal = floatval($stmtW->fetchColumn() ?: 0.00);

            if ($currBal < $portalFee) {
                $pdo->rollBack();
                Response::error("Insufficient wallet balance (₹" . number_format($currBal, 2) . "). Required service fee for Monthly IT Filing is ₹" . number_format($portalFee, 2) . ". Please top up wallet.", 422);
            }

            // 5. Debit retailer wallet
            $newBalance = $currBal - $portalFee;
            $stmtUpW = $pdo->prepare("UPDATE wallets SET balance = :bal, updated_at = NOW() WHERE user_id = :rid");
            $stmtUpW->execute(['bal' => $newBalance, 'rid' => $retailerId]);

            // 6. Record audit ledger
            $ack = 'ITR' . date('Ym') . rand(100000, 999999);
            $pan = !empty($customer['income_tax_login_id']) ? strtoupper(substr($customer['income_tax_login_id'], 0, 10)) : 'PANPENDING';

            $stmtLedger = $pdo->prepare("
                INSERT INTO audit_ledger (tenant_id, reference_id, actor_id, action_type, debit_user_id, credit_user_id, amount, balance_after, narration, created_at)
                VALUES (:tid, :ref, :actor, 'MONTHLY_IT_FILING', :debit, NULL, :amt, :after, :narr, NOW())
            ");
            $stmtLedger->execute([
                'tid'   => $tenantId,
                'ref'   => $ack,
                'actor' => $retailerId,
                'debit' => $retailerId,
                'amt'   => $portalFee,
                'after' => $newBalance,
                'narr'  => "Monthly IT Filing - " . $customer['full_name'] . " (" . $month . ")"
            ]);

            // 7. Insert ITR filing record
            $docsPayload = json_encode([
                'month'          => $month,
                'invoices_count' => count($invoices),
                'invoices'       => $invoices,
                'notes'          => $notes,
                'submitted_by'   => $actor['name'] ?? 'Retailer'
            ]);

            $stmtFiling = $pdo->prepare("
                INSERT INTO itr_filings 
                (tenant_id, retailer_id, operator_id, ack_number, client_name, pan, assessment_year, itr_form, gross_salary, optimal_regime, tax_savings, net_refund, status, documents_payload, mobile, email, bank_period, portal_fee, retailer_margin, created_at)
                VALUES 
                (:tid, :rid, :oid, :ack, :client, :pan, '2025-26', 'Monthly IT Return', 0, 'MONTHLY_RETURN', 0, 0, 'PENDING_APPROVAL', :docs, :mobile, :email, :bperiod, :fee, 0.00, NOW())
                RETURNING *
            ");
            $stmtFiling->execute([
                'tid'     => $tenantId,
                'rid'     => $retailerId,
                'oid'     => $customerId,
                'ack'     => $ack,
                'client'  => $customer['full_name'],
                'pan'     => $pan,
                'docs'    => $docsPayload,
                'mobile'  => $customer['mobile'] ?? '',
                'email'   => $customer['email'] ?? '',
                'bperiod' => $month,
                'fee'     => $portalFee
            ]);
            $filing = $stmtFiling->fetch(PDO::FETCH_ASSOC);

            // 8. Mark customer invoices as FILED
            $stmtMark = $pdo->prepare("UPDATE customer_invoices SET status = 'FILED', updated_at = NOW() WHERE customer_id = :cid AND month = :m");
            $stmtMark->execute(['cid' => $customerId, 'm' => $month]);

            // 9. Notify Admin & Super Admin
            \App\Models\Notification::create([
                'tenant_id' => $tenantId,
                'title'     => "New Monthly IT Filing: " . $customer['full_name'] . " (" . $month . ")",
                'message'   => "Retailer submitted monthly return with " . count($invoices) . " attached invoices. Wallet deducted ₹" . number_format($portalFee, 2) . ". Ready for verification.",
                'type'      => "filing",
                'is_read'   => false,
            ]);

            $pdo->commit();

            Response::json([
                'status'     => 'success',
                'message'    => "✓ Monthly IT Filing for {$customer['full_name']} ({$month}) submitted successfully! ₹" . number_format($portalFee, 2) . " deducted from wallet.",
                'filing_id'  => $filing['id'] ?? $ack,
                'ack_number' => $ack,
                'filing_status' => 'PENDING_APPROVAL',
                'balance'    => $newBalance
            ], 201);
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Response::error('Failed to submit monthly IT filing: ' . $e->getMessage(), 500);
        }
    }
}
