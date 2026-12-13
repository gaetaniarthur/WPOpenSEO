(() => {
    'use strict';
    const id = document.currentScript?.dataset.measurement;
    if (!/^G-[A-Z0-9]{4,20}$/.test(id) || navigator.globalPrivacyControl || navigator.doNotTrack === '1') return;
    const flag = 'ga-disable-' + id;
    let started = false;
    let allowed = window.csgsAnalyticsConsent === true;
    function update(granted) {
        allowed = granted === true;
        if (started) {
            window[flag] = !allowed;
            window.gtag('consent', 'update', {analytics_storage: allowed ? 'granted' : 'denied'});
            return;
        }
        if (!allowed || document.readyState === 'loading' || window[flag] || window.gtag || window.google_tag_manager ||
            window.dataLayer?.length || document.querySelector('script[src*="googletagmanager.com/"],script[src*="google-analytics.com/"]')) return;
        started = true;
        window.dataLayer = window.dataLayer || [];
        window.gtag = function () { window.dataLayer.push(arguments); };
        window.gtag('consent', 'default', {
            analytics_storage: 'granted', ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied'
        });
        window.gtag('js', new Date());
        window.gtag('config', id, {allow_google_signals: false, allow_ad_personalization_signals: false});
        const script = document.createElement('script');
        script.async = true;
        script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
        document.head.appendChild(script);
    }
    document.addEventListener('csgs:analytics-consent', e => update(e.detail === true));
    document.addEventListener('wp_listen_for_consent_change', e => {
        if (e.detail?.statistics !== undefined) update(e.detail.statistics === 'allow');
    });
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => update(allowed), {once: true});
    } else update(allowed);
})();
