import { Search, X } from 'lucide-react';
import { Button } from '@/Components/ui/button';

interface SearchBarProps {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
}

export default function SearchBar({
    value,
    onChange,
    placeholder = 'Cari no. penugasan atau pelanggan...',
}: SearchBarProps) {
    return (
        <div className="relative w-full">
            <Search
                size={14}
                className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-zinc-400"
            />
            <input
                type="text"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={placeholder}
                className="w-full h-8 pl-8 pr-7 text-xs bg-white border border-zinc-200 rounded-lg text-zinc-900 placeholder:text-zinc-400 focus:outline-none focus:border-zinc-400 transition-colors"
            />
            {value && (
                <Button
                    variant="icon"
                    size="icon-sm"
                    onClick={() => onChange('')}
                    className="absolute right-1 top-1/2 -translate-y-1/2 h-6 w-6 text-zinc-400 hover:text-zinc-600"
                    aria-label="Bersihkan pencarian"
                    title="Bersihkan pencarian"
                >
                    <X />
                </Button>
            )}
        </div>
    );
}
