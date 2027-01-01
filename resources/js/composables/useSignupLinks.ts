import { usePage } from '@inertiajs/vue3';
import { download, home, register } from '@/routes';

/**
 * Links to the home, download and register pages that carry on the sign-up label in this page's
 * address (#8704), such as `?from=reddit_01`. Nothing is stored in the browser, so a link that
 * doesn't come from here loses it. Call the functions in the template or a `computed`.
 */
export function useSignupLinks() {
    const page = usePage();
    const withLabel = (query: Record<string, string> = {}) => ({
        query: { ...query, from: page.props.signupLabel ?? undefined },
    });

    return {
        withLabel,
        home: (query?: Record<string, string>) => home(withLabel(query)),
        download: () => download(withLabel()),
        register: () => register(withLabel()),
    };
}
