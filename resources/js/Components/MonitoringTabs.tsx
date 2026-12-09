import { Link } from '@inertiajs/react';
import { MapPin, PackageSearch } from 'lucide-react';

interface MonitoringTabsProps {
    activeTab: 'checkpoint' | 'cargo';
}

export default function MonitoringTabs({ activeTab }: MonitoringTabsProps) {
    const tabs: {
        key: 'checkpoint' | 'cargo';
        label: string;
        href: string;
        icon: React.ElementType;
    }[] = [
        {
            key: 'checkpoint',
            label: 'Checkpoint Monitoring',
            href: '/monitoring-checkpoint',
            icon: MapPin,
        },
        {
            key: 'cargo',
            label: 'Cargo Monitoring',
            href: '/monitoring-barang',
            icon: PackageSearch,
        },
    ];

    return (
        <nav aria-label="Monitoring views" className="inline-flex items-center bg-zinc-100/90 p-1 rounded-xl gap-1 border border-zinc-200/70">
            {tabs.map((tab) => {
                const isActive = activeTab === tab.key;
                const Icon = tab.icon;
                return (
                    <Link
                        key={tab.key}
                        href={tab.href}
                        aria-current={isActive ? 'page' : undefined}
                        className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-lg text-xs font-semibold transition-all ${
                            isActive
                                ? 'bg-[#06283A] text-white shadow-xs'
                                : 'text-zinc-600 hover:text-zinc-900 hover:bg-white/60'
                        }`}
                    >
                        <Icon size={15} aria-hidden="true" />
                        <span>{tab.label}</span>
                    </Link>
                );
            })}
        </nav>
    );
}
