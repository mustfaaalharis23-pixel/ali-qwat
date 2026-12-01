import { lazy, Suspense, type ComponentType } from 'react';
import type { RouteObject } from 'react-router';
import { PageSpinner } from '../components/ui/Spinner';

/**
 * A module of the admin application: the screens of one area (sales, purchases, items, ...).
 * Every resources/js/admin/modules/{name}/index.tsx exports one as its default, and the router picks it up on its own,
 * so a module never edits a shared file to add its screens. Paths are the panel's own (/orders, /reports/golden).
 */
export interface AdminModule {
    routes: RouteObject[];
}

export function defineModule(module: AdminModule): AdminModule {
    return module;
}

/**
 * A screen loaded only when it is opened: page(() => import('./OrdersPage'), 'OrdersPage').
 * Each screen is its own small file in the build, so the first visit downloads the shell and the screen it opens, not all of them.
 */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export function page<M extends Record<string, any>>(load: () => Promise<M>, name: keyof M & string) {
    const Lazy = lazy(() =>
        load()
            // eslint-disable-next-line @typescript-eslint/no-explicit-any
            .then((module) => ({ default: module[name] as ComponentType<any> }))
            .catch((error: unknown) => (reloadForNewBuild(error) ? new Promise<never>(() => {}) : Promise.reject(error))),
    );
    return function Page(props: Record<string, unknown>) {
        return (
            <Suspense fallback={<PageSpinner />}>
                <Lazy {...props} />
            </Suspense>
        );
    };
}

const RELOADED_AT = 'admin.reloaded_for_new_build';
let reloading = false;

/** Whether the browser could not download a file of the build: Chrome, Firefox, and Safari each word it their own way. */
function isMissingBuildFile(error: unknown): boolean {
    return error instanceof Error && /dynamically imported module|Importing a module script failed|Unable to preload CSS/i.test(error.message);
}

/**
 * After a new build, a page that was already open still asks for the old file names, which are gone. Instead of an error, the page
 * loads itself again, once, and gets the new names. A second failure within a minute is a real error, so it is shown.
 * Returns whether the page is reloading.
 */
export function reloadForNewBuild(error: unknown): boolean {
    if (reloading) return true;
    if (!isMissingBuildFile(error)) return false;
    if (Date.now() - Number(sessionStorage.getItem(RELOADED_AT) ?? 0) < 60_000) return false;

    reloading = true;
    sessionStorage.setItem(RELOADED_AT, String(Date.now()));
    window.location.reload();
    return true;
}
