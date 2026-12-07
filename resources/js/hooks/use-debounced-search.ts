import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

/**
 * Ro'yxat qidiruvi: yozish to'xtagach so'rov yuboradi va sahifa holatini saqlaydi,
 * shuning uchun qidiruv maydoni fokusni yo'qotmaydi.
 */
export function useDebouncedSearch(
    url: string,
    initialSearch: string | null,
    extraParams: Record<string, string | number | boolean | undefined> = {},
    delay = 400,
) {
    const [searchQuery, setSearchQuery] = useState(initialSearch || '');
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

    useEffect(() => {
        return () => {
            if (timer.current) {
                clearTimeout(timer.current);
            }
        };
    }, []);

    const handleSearch = (value: string) => {
        setSearchQuery(value);

        if (timer.current) {
            clearTimeout(timer.current);
        }

        timer.current = setTimeout(() => {
            router.get(url, { ...extraParams, search: value || undefined, page: 1 }, { preserveState: true, preserveScroll: true, replace: true });
        }, delay);
    };

    return { searchQuery, handleSearch };
}
