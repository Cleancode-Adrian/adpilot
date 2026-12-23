import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { type NavItem } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';

const KEY = 'adpilot.menu';

/** Zapamiętane w przeglądarce: które grupy menu są rozwinięte. */
function readOpen(): Record<string, boolean> {
    try {
        return JSON.parse(localStorage.getItem(KEY) ?? '{}') ?? {};
    } catch {
        return {};
    }
}

/** Grupa menu. Z nazwą – zwijana; grupa z otwartą stroną rozwija się sama. Bez nazwy – zawsze widoczna. */
export function NavMain({ items = [], label = '', defaultOpen = false }: { items: NavItem[]; label?: string; defaultOpen?: boolean }) {
    const path = usePage().url.split('?')[0];
    const { state, isMobile } = useSidebar();
    const isActive = (item: NavItem) => item.url === path || (item.url !== '/' && path.startsWith(item.url + '/') && !path.endsWith('/create'));
    const active = items.some(isActive);
    const [open, setOpen] = useState(() => active || (readOpen()[label] ?? defaultOpen));
    useEffect(() => {
        if (active) setOpen(true);
    }, [active]);
    const toggle = (value: boolean) => {
        setOpen(value);
        try {
            localStorage.setItem(KEY, JSON.stringify({ ...readOpen(), [label]: value }));
        } catch {
            /* tryb prywatny – menu działa, tylko nie pamięta ustawienia */
        }
    };
    if (items.length === 0) return null;

    const menu = (
        <SidebarMenu>
            {items.map((item) => (
                <SidebarMenuItem key={item.title}>
                    <SidebarMenuButton asChild isActive={isActive(item)}>
                        <Link href={item.url} prefetch={item.url !== '/'}>
                            {item.icon && <item.icon />}
                            <span>{item.title}</span>
                        </Link>
                    </SidebarMenuButton>
                    {!!item.badge && <SidebarMenuBadge className="bg-red-600 !text-white">{item.badge}</SidebarMenuBadge>}
                </SidebarMenuItem>
            ))}
        </SidebarMenu>
    );
    if (!label) return <SidebarGroup className="px-2 py-0">{menu}</SidebarGroup>;

    // zwinięte menu boczne (same ikony) pokazuje wszystkie pozycje
    const iconsOnly = state === 'collapsed' && !isMobile;
    const badge = items.reduce((sum, i) => sum + (i.badge ?? 0), 0);
    return (
        <Collapsible open={open || iconsOnly} onOpenChange={toggle} asChild>
            <SidebarGroup className="px-2 py-0">
                <SidebarGroupLabel asChild>
                    <CollapsibleTrigger className="hover:bg-sidebar-accent hover:text-sidebar-accent-foreground w-full cursor-pointer gap-1.5">
                        <ChevronRight className={`!size-3.5 transition-transform ${open ? 'rotate-90' : ''}`} />
                        <span className="flex-1 text-left">{label}</span>
                        {!open && badge > 0 && (
                            <span className="flex h-5 min-w-5 items-center justify-center rounded-md bg-red-600 px-1 text-xs font-medium text-white tabular-nums">
                                {badge}
                            </span>
                        )}
                    </CollapsibleTrigger>
                </SidebarGroupLabel>
                <CollapsibleContent>{menu}</CollapsibleContent>
            </SidebarGroup>
        </Collapsible>
    );
}
