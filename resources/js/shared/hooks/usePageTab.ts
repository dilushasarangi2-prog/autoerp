/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useSearchParams } from 'react-router-dom';

export function usePageTab<T extends string>(tabs: readonly { id: T }[], defaultTab: T) {
    const [params, setParams] = useSearchParams();
    const requested = params.get('tab');
    const active = tabs.find(({ id }) => id === requested)?.id ?? defaultTab;

    function open(tab: T) {
        if (tab === active) return;
        const next = new URLSearchParams(params);
        if (tab === defaultTab) next.delete('tab');
        else next.set('tab', tab);
        setParams(next, { preventScrollReset: true });
    }

    return { active, open };
}
