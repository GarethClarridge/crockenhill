/**
 * Keeps the page's head in step with a listing that changes without a page load.
 *
 * App\Seo\DocumentHead names the event and says what each value means. The
 * title arrives complete, so nothing is added here. A missing key is left alone.
 */
const setAttribute = (selector, attribute, value) => {
    if (typeof value === 'string') {
        document.head.querySelector(selector)?.setAttribute(attribute, value);
    }
};

window.addEventListener('document-head-updated', ({ detail }) => {
    if (typeof detail.title === 'string') {
        document.title = detail.title;
    }

    setAttribute('meta[name="description"]', 'content', detail.description);
    setAttribute('link[rel="canonical"]', 'href', detail.canonical);
    setAttribute('meta[name="robots"]', 'content', detail.robots);
});
