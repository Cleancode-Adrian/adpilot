import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BarChart3,
    Building2,
    CalendarDays,
    FileSignature,
    Handshake,
    Inbox,
    Layers,
    Lightbulb,
    ListChecks,
    Megaphone,
    Palette,
    ScanSearch,
    ShieldCheck,
    Sun,
    Target,
    UsersRound,
    Wallet,
} from 'lucide-react';
import AppLogo from './app-logo';

export function AppSidebar() {
    const { admin, care_due, wp_alerts, sites_down, requests_new, leads_hot } = usePage<SharedData>().props;

    // Menu w zwijanych grupach: start (zawsze widoczny) → klienci → pozyskiwanie → oferty i pieniądze → reklamy → administracja
    const start: NavItem[] = [
        { title: 'Dziś', url: '/today', icon: Sun, badge: (sites_down ?? 0) + (requests_new ?? 0) },
        { title: 'Tydzień', url: '/week', icon: CalendarDays },
    ];
    const work: NavItem[] = [
        { title: 'Lista klientów', url: '/clients', icon: Building2, badge: wp_alerts },
        { title: 'Agencje', url: '/agencies', icon: Handshake },
        { title: 'Zadania i opieka', url: '/care', icon: ShieldCheck, badge: care_due },
        { title: 'Zgłoszenia', url: '/requests', icon: Inbox, badge: requests_new },
    ];
    const sales: NavItem[] = [
        { title: 'Leady', url: '/leads', icon: Target, badge: leads_hot },
        ...(admin
            ? [
                  { title: 'Okazje u klientów', url: '/opportunities', icon: Lightbulb },
                  { title: 'Testy i polecenia', url: '/growth', icon: Megaphone },
              ]
            : []),
        { title: 'Audyt strony', url: '/audits', icon: ScanSearch },
        { title: 'Audyt zbiorczy', url: '/audit-batches', icon: Layers },
    ];
    const finance: NavItem[] = admin
        ? [
              { title: 'Oferty', url: '/quotes', icon: FileSignature },
              { title: 'Rozliczenia', url: '/billing', icon: Wallet },
          ]
        : [];
    const ads: NavItem[] = [
        { title: 'Wyniki reklam', url: '/dashboard', icon: BarChart3 },
        { title: 'Zadania reklamowe', url: '/tasks', icon: ListChecks },
    ];
    const adminItems: NavItem[] = admin
        ? [
              { title: 'Status systemu', url: '/admin/status', icon: Activity, badge: admin.problems },
              { title: 'Ustawienia agencji', url: '/admin/settings', icon: Palette },
              { title: 'Zespół', url: '/admin/team', icon: UsersRound },
          ]
        : [];

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/today" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={start} />
                <NavMain items={work} label="Klienci" defaultOpen />
                <NavMain items={sales} label="Pozyskiwanie" />
                <NavMain items={finance} label="Oferty i pieniądze" />
                <NavMain items={ads} label="Reklamy" />
                <NavMain items={adminItems} label="Administracja" />
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
