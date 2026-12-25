import { lazy, Suspense, ComponentType } from 'react';
import { useAppBrandingHead } from './branding';
import { MantineProvider, Center, Loader } from '@mantine/core';
import { theme } from './theme';
import { LanguageProvider } from './i18n/LanguageContext';
import { Notifications } from '@mantine/notifications';
import { ModalsProvider } from '@mantine/modals';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { BrowserRouter, Routes, Route, Navigate } from 'react-router-dom';
import { AuthProvider } from './context/AuthContext';
import ProtectedRoute from './components/Layout/ProtectedRoute';
import AppLayout from './components/Layout/AppShell';
import AdminShell from './components/Layout/AdminShell';

// All page components are lazy-loaded so the main bundle stays small — every
// route, including tiny public ones like /wifi/:routerId, used to force a
// ~2MB download before anything could render. A single <Suspense> above the
// whole <Routes> tree (see AppRoutes below) covers all of them.
//
// Deploys replace dist/assets wholesale, so a tab left open across a deploy
// holds chunk URLs that no longer exist on disk. Clicking into a page whose
// chunk wasn't already loaded then 404s the dynamic import and the route
// silently fails to open. lazyRetry reloads the tab once to pick up the
// fresh index.html/chunk map, rather than leaving the page blank.
// eslint-disable-next-line @typescript-eslint/no-explicit-any
function lazyRetry<T extends { default: ComponentType<any> }>(factory: () => Promise<T>) {
  return lazy(() =>
    factory()
      .then((module) => {
        sessionStorage.removeItem('chunk-reload-attempted');
        return module;
      })
      .catch((error) => {
        if (!sessionStorage.getItem('chunk-reload-attempted')) {
          sessionStorage.setItem('chunk-reload-attempted', '1');
          window.location.reload();
          return new Promise<T>(() => {});
        }
        throw error;
      }),
  );
}

const Login = lazyRetry(() => import('./pages/Login'));
const Register = lazyRetry(() => import('./pages/Register'));
const Install = lazyRetry(() => import('./pages/Install'));
const LicenseAgreement = lazyRetry(() => import('./pages/LicenseAgreement'));
const BuyLicense = lazyRetry(() => import('./pages/BuyLicense'));
const ForgotPassword = lazyRetry(() => import('./pages/ForgotPassword'));
const ResetPassword = lazyRetry(() => import('./pages/ResetPassword'));
const ImpersonateBridge = lazyRetry(() => import('./pages/ImpersonateBridge'));
const Dashboard = lazyRetry(() => import('./pages/Dashboard'));
const Landing = lazyRetry(() => import('./pages/Landing'));
const Clients = lazyRetry(() => import('./pages/Clients'));
const ClientProfile = lazyRetry(() => import('./pages/ClientProfile'));
const PortalUsersAdmin = lazyRetry(() => import('./pages/PortalUsersAdmin'));
const ProductServices = lazyRetry(() => import('./pages/ProductServices'));
const ProductAddons = lazyRetry(() => import('./pages/ProductAddons'));
const ConfigOptions = lazyRetry(() => import('./pages/ConfigOptions'));
const Coupons = lazyRetry(() => import('./pages/Coupons'));
const Quotations = lazyRetry(() => import('./pages/Quotations'));
const Proformas = lazyRetry(() => import('./pages/Proformas'));
const Invoices = lazyRetry(() => import('./pages/Invoices'));
const Orders = lazyRetry(() => import('./pages/Orders'));
const CreditNotes = lazyRetry(() => import('./pages/CreditNotes'));
const BillCategories = lazyRetry(() => import('./pages/BillCategories'));
const Bills = lazyRetry(() => import('./pages/Bills'));
const PaymentsIn = lazyRetry(() => import('./pages/PaymentsIn'));
const ReceivePayments = lazyRetry(() => import('./pages/ReceivePayments'));
const NextBills = lazyRetry(() => import('./pages/NextBills'));
const ClientSubscriptions = lazyRetry(() => import('./pages/ClientSubscriptions'));
const RetainerBilling = lazyRetry(() => import('./pages/RetainerBilling'));
const PaymentsOut = lazyRetry(() => import('./pages/PaymentsOut'));
const Settings = lazyRetry(() => import('./pages/Settings'));
const Users = lazyRetry(() => import('./pages/Users'));
const Sessions = lazyRetry(() => import('./pages/Sessions'));
const Roles = lazyRetry(() => import('./pages/Roles'));
const AdminDashboard = lazyRetry(() => import('./pages/admin/Dashboard'));
const Tenants = lazyRetry(() => import('./pages/admin/Tenants'));
const WifiSettlements = lazyRetry(() => import('./pages/admin/WifiSettlements'));
const ProvisioningIssues = lazyRetry(() => import('./pages/admin/ProvisioningIssues'));
const TenantUsers = lazyRetry(() => import('./pages/admin/TenantUsers'));
const EmailSettings = lazyRetry(() => import('./pages/admin/EmailSettings'));
const SmsSettingsAdmin = lazyRetry(() => import('./pages/admin/SmsSettings'));
const SmsPackagesAdmin = lazyRetry(() => import('./pages/admin/SmsPackages'));
const LicensesAdmin = lazyRetry(() => import('./pages/admin/Licenses'));
const LicensePlansAdmin = lazyRetry(() => import('./pages/admin/LicensePlans'));
const ReleasesAdmin = lazyRetry(() => import('./pages/admin/Releases'));
const SmsPurchasesAdmin = lazyRetry(() => import('./pages/admin/SmsPurchases'));
const SubscriptionPlansAdmin = lazyRetry(() => import('./pages/admin/SubscriptionPlans'));
const TenantProfile = lazyRetry(() => import('./pages/admin/TenantProfile'));
const CurrenciesAdmin = lazyRetry(() => import('./pages/admin/Currencies'));
const PlatformSettingsAdmin = lazyRetry(() => import('./pages/admin/PlatformSettings'));
const PermissionsAdmin = lazyRetry(() => import('./pages/admin/Permissions'));
const RolesAdmin = lazyRetry(() => import('./pages/admin/Roles'));
const TemplatesAdmin = lazyRetry(() => import('./pages/admin/Templates'));
const WhatsappConnectAdmin = lazyRetry(() => import('./pages/admin/WhatsappConnect'));
const ExpenseCategories = lazyRetry(() => import('./pages/ExpenseCategories'));
const Expenses = lazyRetry(() => import('./pages/Expenses'));
const SystemRecords = lazyRetry(() => import('./pages/SystemRecords'));
const SystemRecordExpenses = lazyRetry(() => import('./pages/SystemRecordExpenses'));
const WifiRouters = lazyRetry(() => import('./pages/WifiRouters'));
const WifiPlans = lazyRetry(() => import('./pages/WifiPlans'));
const WifiVoucherPurchases = lazyRetry(() => import('./pages/WifiVoucherPurchases'));
const WifiEarnings = lazyRetry(() => import('./pages/WifiEarnings'));
// SystemVerifications is now mounted as a tab inside Settings.tsx — no standalone route.
const MyVerifications = lazyRetry(() => import('./pages/MyVerifications'));
// Systems, Bank Accounts, System Properties are now accessed via the
// Settings page tabs (Settings.tsx) — no standalone routes needed.
const PettyCash = lazyRetry(() => import('./pages/PettyCash'));
const Statutories = lazyRetry(() => import('./pages/Statutories'));
const StatutorySchedule = lazyRetry(() => import('./pages/StatutorySchedule'));
const Sms = lazyRetry(() => import('./pages/Sms'));
const Subscription = lazyRetry(() => import('./pages/Subscription'));
const Automation = lazyRetry(() => import('./pages/Automation'));
const Broadcast = lazyRetry(() => import('./pages/Broadcast'));
const BroadcastDeliveryReport = lazyRetry(() => import('./pages/BroadcastDeliveryReport'));
const WhatsappContacts = lazyRetry(() => import('./pages/WhatsappContacts'));
const HostingAccounts = lazyRetry(() => import('./pages/HostingAccounts'));
const DiscoverHostingAccounts = lazyRetry(() => import('./pages/DiscoverHostingAccounts'));
const Subdomains = lazyRetry(() => import('./pages/Subdomains'));
const BandwidthUsage = lazyRetry(() => import('./pages/BandwidthUsage'));
const DiskUsage = lazyRetry(() => import('./pages/DiskUsage'));
const BackupStatus = lazyRetry(() => import('./pages/BackupStatus'));
const EmailAccounts = lazyRetry(() => import('./pages/EmailAccounts'));
const MysqlDatabases = lazyRetry(() => import('./pages/MysqlDatabases'));
const HostingPackages = lazyRetry(() => import('./pages/HostingPackages'));
const ServerHealth = lazyRetry(() => import('./pages/ServerHealth'));
const DnsZone = lazyRetry(() => import('./pages/DnsZone'));
const Linode = lazyRetry(() => import('./pages/Linode'));
const InfrastructureOverview = lazyRetry(() => import('./pages/InfrastructureOverview'));
const CronJobs = lazyRetry(() => import('./pages/CronJobs'));
const PhpVersions = lazyRetry(() => import('./pages/PhpVersions'));
const FtpAccounts = lazyRetry(() => import('./pages/FtpAccounts'));
const SslExpiry = lazyRetry(() => import('./pages/SslExpiry'));
const ServiceManagement = lazyRetry(() => import('./pages/ServiceManagement'));
const Domains = lazyRetry(() => import('./pages/Domains'));
const DomainActivity = lazyRetry(() => import('./pages/DomainActivity'));
const DomainDetails = lazyRetry(() => import('./pages/DomainDetails'));
const Tickets = lazyRetry(() => import('./pages/Tickets'));
const SiteHealth = lazyRetry(() => import('./pages/SiteHealth'));
const CannedReplies = lazyRetry(() => import('./pages/CannedReplies'));
const Announcements = lazyRetry(() => import('./pages/Announcements'));
const Knowledgebase = lazyRetry(() => import('./pages/Knowledgebase'));
const FieldMarketing = lazyRetry(() => import('./pages/FieldMarketing'));
const SocialMedia = lazyRetry(() => import('./pages/SocialMedia'));
const ServedCustomers = lazyRetry(() => import('./pages/ServedCustomers'));
const Archive = lazyRetry(() => import('./pages/Archive'));
const StaffReports = lazyRetry(() => import('./pages/StaffReports'));
const Attendance = lazyRetry(() => import('./pages/Attendance'));
const WorkLocations = lazyRetry(() => import('./pages/WorkLocations'));
const StaffTargets = lazyRetry(() => import('./pages/StaffTargets'));
const UserProfile = lazyRetry(() => import('./pages/UserProfile'));
const Leave = lazyRetry(() => import('./pages/Leave'));
const Payroll = lazyRetry(() => import('./pages/Payroll'));
const Collection = lazyRetry(() => import('./pages/Collection'));
const Followups = lazyRetry(() => import('./pages/Followups'));
const ResellerApplications = lazyRetry(() => import('./pages/ResellerApplications'));
const Wallet = lazyRetry(() => import('./pages/Wallet'));
const MyCollections = lazyRetry(() => import('./pages/MyCollections'));
const SatisfactionCalls = lazyRetry(() => import('./pages/SatisfactionCalls'));
const Appointments = lazyRetry(() => import('./pages/Appointments'));
import PortalShell from './components/Layout/PortalShell';
const PortalDashboard = lazyRetry(() => import('./pages/portal/PortalDashboard'));
const PortalDocuments = lazyRetry(() => import('./pages/portal/PortalDocuments'));
const PortalPayments = lazyRetry(() => import('./pages/portal/PortalPayments'));
const PortalWallet = lazyRetry(() => import('./pages/portal/PortalWallet'));
const PortalReseller = lazyRetry(() => import('./pages/portal/PortalReseller'));
const PortalStatement = lazyRetry(() => import('./pages/portal/PortalStatement'));
const PortalSubscriptions = lazyRetry(() => import('./pages/portal/PortalSubscriptions'));
const PortalWifi = lazyRetry(() => import('./pages/portal/PortalWifi'));
const PortalHosting = lazyRetry(() => import('./pages/portal/PortalHosting'));
const PortalServers = lazyRetry(() => import('./pages/portal/PortalServers'));
const PortalLinodeServerPage = lazyRetry(() => import('./pages/portal/PortalLinodeServerPage'));
const PortalDomains = lazyRetry(() => import('./pages/portal/PortalDomains'));
const PortalTickets = lazyRetry(() => import('./pages/portal/PortalTickets'));
const PortalServiceDetails = lazyRetry(() => import('./pages/portal/PortalServiceDetails'));
const PortalDomainDetails = lazyRetry(() => import('./pages/portal/PortalDomainDetails'));
const PortalInvoiceView = lazyRetry(() => import('./pages/portal/PortalInvoiceView'));
const PortalTicketNew = lazyRetry(() => import('./pages/portal/PortalTicketNew'));
const PortalTicketView = lazyRetry(() => import('./pages/portal/PortalTicketView'));
const PortalLogin = lazyRetry(() => import('./pages/portal/PortalLogin'));
const PortalForgotPassword = lazyRetry(() => import('./pages/portal/PortalForgotPassword'));
const PortalRegister = lazyRetry(() => import('./pages/portal/PortalRegister'));
const PortalAnnouncements = lazyRetry(() => import('./pages/portal/PortalAnnouncements'));
const PortalKnowledgebase = lazyRetry(() => import('./pages/portal/PortalKnowledgebase'));
const PortalProductServices = lazyRetry(() => import('./pages/portal/PortalProductServices'));
const PortalProfile = lazyRetry(() => import('./pages/portal/PortalProfile'));
const PortalUsers = lazyRetry(() => import('./pages/portal/PortalUsers'));
import OrderRoute from './components/order/OrderRoute';
const OrderIndex = lazyRetry(() => import('./pages/order/OrderIndex'));
const OrderCategory = lazyRetry(() => import('./pages/order/OrderCategory'));
const OrderDomain = lazyRetry(() => import('./pages/order/OrderDomain'));
const RevenueSummary = lazyRetry(() => import('./pages/reports/RevenueSummary'));
const OutstandingAging = lazyRetry(() => import('./pages/reports/OutstandingAging'));
const ClientStatementReport = lazyRetry(() => import('./pages/reports/ClientStatementReport'));
const PaymentCollectionReport = lazyRetry(() => import('./pages/reports/PaymentCollectionReport'));
const ExpenseReportPage = lazyRetry(() => import('./pages/reports/ExpenseReportPage'));
const SystemRecordsReportPage = lazyRetry(() => import('./pages/reports/SystemRecordsReportPage'));
const BankBalanceStatementReportPage = lazyRetry(() => import('./pages/reports/BankBalanceStatementReportPage'));
const SystemVerificationsReportPage = lazyRetry(() => import('./pages/reports/SystemVerificationsReportPage'));
const ProfitLossReport = lazyRetry(() => import('./pages/reports/ProfitLossReport'));
const StatutoryComplianceReport = lazyRetry(() => import('./pages/reports/StatutoryComplianceReport'));
const SubscriptionReportPage = lazyRetry(() => import('./pages/reports/SubscriptionReportPage'));
const CollectionEffectivenessReport = lazyRetry(() => import('./pages/reports/CollectionEffectivenessReport'));
const CommunicationLogReport = lazyRetry(() => import('./pages/reports/CommunicationLogReport'));
const SatisfactionReportPage = lazyRetry(() => import('./pages/reports/SatisfactionReport'));
const SubscriptionExpired = lazyRetry(() => import('./pages/SubscriptionExpired'));
const LicenseInactive = lazyRetry(() => import('./pages/LicenseInactive'));
const PesapalCallback = lazyRetry(() => import('./pages/PesapalCallback'));
const PayInvoice = lazyRetry(() => import('./pages/PayInvoice'));
const WifiCheckout = lazyRetry(() => import('./pages/public/WifiCheckout'));
const WifiBalanceCheck = lazyRetry(() => import('./pages/public/WifiBalanceCheck'));

import '@mantine/core/styles.css';
import '@mantine/dates/styles.css';
import '@mantine/notifications/styles.css';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: { retry: 1, refetchOnWindowFocus: false },
  },
});

function AppBrandingHead() {
  useAppBrandingHead();
  return null;
}

/** Shown only while a lazy-loaded chunk is still downloading. */
function LazyPageFallback() {
  return (
    <Center mih="100vh">
      <Loader />
    </Center>
  );
}

export default function App() {
  return (
    <MantineProvider theme={theme} defaultColorScheme="auto">
      <Notifications position="top-right" />
      <LanguageProvider>
      <ModalsProvider>
        <QueryClientProvider client={queryClient}>
          <BrowserRouter>
            <AuthProvider>
              <AppBrandingHead />
              <Suspense fallback={<LazyPageFallback />}>
              <Routes>
                <Route path="/" element={<Landing />} />
                <Route path="/login" element={<Login />} />
                <Route path="/register" element={<Register />} />
                <Route path="/install" element={<Install />} />
                <Route path="/license-agreement" element={<LicenseAgreement />} />
                <Route path="/buy-license" element={<BuyLicense />} />
                <Route path="/portal/login" element={<PortalLogin />} />
                <Route path="/portal/forgot-password" element={<PortalForgotPassword />} />
                <Route path="/portal/register" element={<PortalRegister />} />
                <Route path="/forgot-password" element={<ForgotPassword />} />
                <Route path="/reset-password" element={<ResetPassword />} />
                <Route path="/impersonate-bridge" element={<ImpersonateBridge />} />
                <Route path="/pesapal/callback" element={<PesapalCallback />} />
                <Route path="/pay/:id" element={<PayInvoice />} />
                <Route path="/wifi/:routerId" element={<WifiCheckout />} />
                <Route path="/wifi/:routerId/status/:purchaseId" element={<WifiCheckout />} />
                <Route path="/wifi/:routerId/balance" element={<WifiBalanceCheck />} />

                {/* Subscription expired (standalone, no sidebar) */}
                <Route
                  path="/subscription/expired"
                  element={
                    <ProtectedRoute allowExpired>
                      <SubscriptionExpired />
                    </ProtectedRoute>
                  }
                />

                {/* Self-hosted install's license inactive (standalone, no sidebar) */}
                <Route
                  path="/license-inactive"
                  element={
                    <ProtectedRoute allowExpired>
                      <LicenseInactive />
                    </ProtectedRoute>
                  }
                />

                {/* Super Admin routes */}
                <Route
                  element={
                    <ProtectedRoute requiredRole="super_admin">
                      <AdminShell />
                    </ProtectedRoute>
                  }
                >
                  <Route path="/admin/dashboard" element={<AdminDashboard />} />
                  <Route path="/admin/tenants" element={<Tenants />} />
                  <Route path="/admin/wifi-settlements" element={<WifiSettlements />} />
                  <Route path="/admin/provisioning-issues" element={<ProvisioningIssues />} />
                  <Route path="/admin/tenants/:tenantId" element={<TenantProfile />} />
                  <Route path="/admin/tenants/:tenantId/users" element={<TenantUsers />} />
                  <Route path="/admin/email-settings" element={<EmailSettings />} />
                  <Route path="/admin/email-templates" element={<TemplatesAdmin />} />
                  <Route path="/admin/sms-settings" element={<SmsSettingsAdmin />} />
                  <Route path="/admin/sms-packages" element={<SmsPackagesAdmin />} />
                  <Route path="/admin/licenses" element={<LicensesAdmin />} />
                  <Route path="/admin/license-plans" element={<LicensePlansAdmin />} />
                  <Route path="/admin/releases" element={<ReleasesAdmin />} />
                  <Route path="/admin/sms-purchases" element={<SmsPurchasesAdmin />} />
                  <Route path="/admin/subscription-plans" element={<SubscriptionPlansAdmin />} />
                  <Route path="/admin/currencies" element={<CurrenciesAdmin />} />
                  <Route path="/admin/permissions" element={<PermissionsAdmin />} />
                  <Route path="/admin/roles" element={<RolesAdmin />} />
                  <Route path="/admin/platform-settings" element={<PlatformSettingsAdmin />} />
                  <Route path="/admin/whatsapp-connect" element={<WhatsappConnectAdmin />} />
                </Route>

                {/* Tenant user routes */}
                <Route
                  element={
                    <ProtectedRoute>
                      <AppLayout />
                    </ProtectedRoute>
                  }
                >
                  <Route path="/dashboard" element={<Dashboard />} />
                  <Route path="/clients" element={<Clients />} />
                  <Route path="/clients/:clientId" element={<ClientProfile />} />
                  <Route path="/portal-users" element={<PortalUsersAdmin />} />
                  <Route path="/product-services" element={<ProductServices />} />
                  <Route path="/product-addons" element={<ProductAddons />} />
                  <Route path="/config-options" element={<ConfigOptions />} />
                  <Route path="/coupons" element={<Coupons />} />
                  <Route path="/quotations" element={<Quotations />} />
                  <Route path="/proformas" element={<Proformas />} />
                  <Route path="/invoices" element={<Invoices />} />
                  <Route path="/orders" element={<Orders />} />
                  <Route path="/credit-notes" element={<CreditNotes />} />
                  <Route path="/payments-in" element={<PaymentsIn />} />
                  <Route path="/receive-payments" element={<ReceivePayments />} />
                  <Route path="/client-subscriptions" element={<ClientSubscriptions />} />
                  <Route path="/client-billed" element={<RetainerBilling />} />
                  <Route path="/next-bills" element={<NextBills />} />
                  <Route path="/statutories" element={<Statutories />} />
                  <Route path="/statutory-schedule" element={<StatutorySchedule />} />
                  <Route path="/bills" element={<Bills />} />
                  <Route path="/bill-categories" element={<BillCategories />} />
                  <Route path="/payments-out" element={<PaymentsOut />} />
                  <Route path="/expense-categories" element={<ExpenseCategories />} />
                  <Route path="/expenses" element={<Expenses />} />
                  <Route path="/petty-cash" element={<PettyCash />} />
                  <Route path="/system-records" element={<SystemRecords />} />
                  <Route path="/system-record-expenses" element={<SystemRecordExpenses />} />
                  <Route path="/wifi-routers" element={<WifiRouters />} />
                  <Route path="/wifi-plans" element={<WifiPlans />} />
                  <Route path="/wifi-voucher-purchases" element={<WifiVoucherPurchases />} />
                  <Route path="/wifi-earnings" element={<WifiEarnings />} />
                  <Route path="/my-verifications" element={<MyVerifications />} />
                  <Route path="/users" element={<Users />} />
                  <Route path="/users/:userId/profile" element={<UserProfile />} />
                  <Route path="/leave" element={<Leave />} />
                  <Route path="/payroll" element={<Payroll />} />
                  <Route path="/sessions" element={<Sessions />} />
                  <Route path="/roles" element={<Roles />} />
                  <Route path="/sms" element={<Sms />} />
                  <Route path="/subscription" element={<Subscription />} />
                  <Route path="/collection" element={<Collection />} />
                  <Route path="/followups" element={<Followups />} />
                  <Route path="/reseller-applications" element={<ResellerApplications />} />
                  <Route path="/wallet" element={<Wallet />} />
                  <Route path="/my-collections" element={<MyCollections />} />
                  <Route path="/satisfaction-calls" element={<SatisfactionCalls />} />
                  <Route path="/appointments" element={<Appointments />} />
                  <Route path="/automation" element={<Automation />} />
                  <Route path="/broadcast" element={<Broadcast />} />
                  <Route path="/broadcast/:id/delivery-report" element={<BroadcastDeliveryReport />} />
                  <Route path="/whatsapp-contacts" element={<WhatsappContacts />} />
                  <Route path="/hosting" element={<HostingAccounts />} />
                  <Route path="/hosting/discover" element={<DiscoverHostingAccounts />} />
                  <Route path="/hosting/subdomains" element={<Subdomains />} />
                  <Route path="/hosting/bandwidth" element={<BandwidthUsage />} />
                  <Route path="/hosting/disk-usage" element={<DiskUsage />} />
                  <Route path="/hosting/backup-status" element={<BackupStatus />} />
                  <Route path="/hosting/email-accounts" element={<EmailAccounts />} />
                  <Route path="/hosting/mysql-databases" element={<MysqlDatabases />} />
                  <Route path="/hosting/packages" element={<HostingPackages />} />
                  <Route path="/hosting/health" element={<ServerHealth />} />
                  <Route path="/hosting/dns-zone" element={<DnsZone />} />
                  <Route path="/linode" element={<Linode />} />
                  <Route path="/infrastructure" element={<InfrastructureOverview />} />
                  <Route path="/hosting/cron-jobs" element={<CronJobs />} />
                  <Route path="/hosting/php-versions" element={<PhpVersions />} />
                  <Route path="/hosting/ftp-accounts" element={<FtpAccounts />} />
                  <Route path="/domains/ssl-expiry" element={<SslExpiry />} />
                  <Route path="/hosting/services" element={<ServiceManagement />} />
                  <Route path="/domains" element={<Domains />} />
                  <Route path="/domains/archive" element={<Domains archiveMode />} />
                  <Route path="/domains/activity" element={<DomainActivity />} />
                  <Route path="/domains/:id" element={<DomainDetails />} />
                  <Route path="/site-health" element={<SiteHealth />} />
                  <Route path="/tickets" element={<Tickets />} />
                  <Route path="/canned-replies" element={<CannedReplies />} />
                  <Route path="/announcements" element={<Announcements />} />
                  <Route path="/knowledgebase" element={<Knowledgebase />} />
                  <Route path="/field-marketing" element={<FieldMarketing />} />
                  <Route path="/social-media" element={<SocialMedia />} />
                  <Route path="/served-customers" element={<ServedCustomers />} />
                  <Route path="/archive" element={<Archive />} />
                  <Route path="/staff-reports" element={<StaffReports />} />
                  <Route path="/attendance" element={<Attendance />} />
                  <Route path="/work-locations" element={<WorkLocations />} />
                  <Route path="/staff-targets" element={<StaffTargets />} />
                  <Route path="/reports/revenue" element={<RevenueSummary />} />
                  <Route path="/reports/aging" element={<OutstandingAging />} />
                  <Route path="/reports/client-statement" element={<ClientStatementReport />} />
                  <Route path="/reports/payment-collection" element={<PaymentCollectionReport />} />
                  <Route path="/reports/expenses" element={<ExpenseReportPage />} />
                  <Route path="/reports/system-records" element={<SystemRecordsReportPage />} />
                  <Route path="/reports/bank-balance-statement" element={<BankBalanceStatementReportPage />} />
                  <Route path="/reports/system-verifications" element={<SystemVerificationsReportPage />} />
                  <Route path="/reports/profit-loss" element={<ProfitLossReport />} />
                  <Route path="/reports/statutory" element={<StatutoryComplianceReport />} />
                  <Route path="/reports/subscriptions" element={<SubscriptionReportPage />} />
                  <Route path="/reports/collection-effectiveness" element={<CollectionEffectivenessReport />} />
                  <Route path="/reports/satisfaction-calls" element={<SatisfactionReportPage />} />
                  <Route path="/reports/communication-log" element={<CommunicationLogReport />} />
                  <Route path="/settings" element={<Settings />} />
                </Route>

                {/* Client Portal routes */}
                <Route
                  element={
                    <ProtectedRoute requiredUserType="client">
                      <PortalShell />
                    </ProtectedRoute>
                  }
                >
                  <Route path="/portal/dashboard" element={<PortalDashboard />} />
                  <Route path="/portal/invoices" element={<PortalDocuments type="invoice" />} />
                  <Route path="/portal/invoices/:id" element={<PortalInvoiceView />} />
                  <Route path="/portal/quotations" element={<PortalDocuments type="quotation" />} />
                  <Route path="/portal/credit-notes" element={<PortalDocuments type="credit_note" />} />
                  <Route path="/portal/payments" element={<PortalPayments />} />
                  <Route path="/portal/wallet" element={<PortalWallet />} />
                  <Route path="/portal/reseller" element={<PortalReseller />} />
                  <Route path="/portal/statement" element={<PortalStatement />} />
                  <Route path="/portal/products-services" element={<PortalProductServices />} />
                  <Route path="/portal/subscriptions" element={<PortalSubscriptions />} />
                  <Route path="/portal/wifi" element={<PortalWifi />} />
                  <Route path="/portal/hosting" element={<PortalHosting />} />
                  <Route path="/portal/servers" element={<PortalServers />} />
                  <Route path="/portal/servers/:id" element={<PortalLinodeServerPage />} />
                  <Route path="/portal/domains" element={<PortalDomains />} />
                  <Route path="/portal/tickets" element={<PortalTickets />} />
                  <Route path="/portal/tickets/new" element={<PortalTicketNew />} />
                  <Route path="/portal/tickets/:id" element={<PortalTicketView />} />
                  <Route path="/portal/hosting/:id" element={<PortalServiceDetails />} />
                  <Route path="/portal/domains/:id" element={<PortalDomainDetails />} />
                  <Route path="/portal/announcements" element={<PortalAnnouncements />} />
                  <Route path="/portal/knowledgebase" element={<PortalKnowledgebase />} />
                  <Route path="/portal/profile" element={<PortalProfile />} />
                  <Route path="/portal/users" element={<PortalUsers />} />
                </Route>

                {/*
                  Storefront. Entered from moinfo.co.tz as /order/<category>?plan=<slug>,
                  so OrderRoute (not ProtectedRoute) guards it — it preserves the
                  chosen plan through login via ?next=.
                */}
                <Route
                  element={
                    <OrderRoute>
                      <PortalShell />
                    </OrderRoute>
                  }
                >
                  <Route path="/order" element={<OrderIndex />} />
                  <Route path="/order/domain" element={<OrderDomain />} />
                  <Route path="/order/:category" element={<OrderCategory />} />
                </Route>

                <Route path="*" element={<Navigate to="/" replace />} />
              </Routes>
              </Suspense>
            </AuthProvider>
          </BrowserRouter>
        </QueryClientProvider>
      </ModalsProvider>
      </LanguageProvider>
    </MantineProvider>
  );
}
