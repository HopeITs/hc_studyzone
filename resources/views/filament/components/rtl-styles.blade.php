<!-- resources/views/filament/components/rtl-styles.blade.php -->
@if(app()->getLocale() === 'ar')
<style>
    html { direction: rtl; }
    [dir="ltr"] { direction: ltr; }

    /*
     * Browsers keep the page's scrollbar on the right even in RTL, beside the
     * sidebar, while the sidebar's own bar opens on its left, beside the page.
     * On desktop each part gets its bar on its own outer edge: the content
     * scrolls inside its container (left), the sidebar's bar moves to the right.
     */
    @media screen and (min-width: 1024px) {
        .fi-body.fi-body-has-navigation.fi-body-has-topbar .fi-main-ctn {
            height: calc(100dvh - var(--topbar-height));
            min-height: 0;
            overflow-x: hidden;
            overflow-y: auto;
        }

        .fi-body.fi-body-has-navigation.fi-body-has-topbar .fi-main {
            flex: 1 0 auto;
            height: auto;
            outline: none;
        }

        .fi-sidebar .fi-sidebar-nav { direction: ltr; }
        .fi-sidebar .fi-sidebar-nav > * { direction: rtl; }
    }
</style>
<script>
    // The content container scrolls, not the page: focus it so the arrow and
    // page keys work before the first click.
    document.addEventListener('DOMContentLoaded', () => {
        if (window.matchMedia('(min-width: 1024px)').matches && document.activeElement === document.body) {
            document.getElementById('fi-main-content')?.focus({ preventScroll: true });
        }
    });
</script>
@endif
