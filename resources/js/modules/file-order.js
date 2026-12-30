// X17.3.6: a project's page opened from a list knows the list (App\Support\FileOrder), so it can offer the previous and the next file.
// The list says its token on `data-file-order`; it is added to a link only when the link is used, so the addresses on the page stay as they are.
// On a page of the file itself (data-file) only the links that stay in the same file keep the token.
const PAGE = /^\/(?:ar|en)\/(?:projects|applications)\/(\d+)(?:\/(?:strength|checklist|finance|restored-items|visits|special-cases|executive-file|purchases))?$/;

const mark = (event) => {
    const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
    if (!link || link.origin !== window.location.origin) return;
    // .hc-step: the previous and next file. The list of sections of a form also uses data-step, on links that must keep their own #.
    if (link.dataset.step && link.closest('.hc-step')) {
        link.hash = window.location.hash; // the open tab stays open in the next file
        return;
    }
    const project = link.pathname.match(PAGE)?.[1];
    if (!project) return;
    const from = link.closest('[data-file-order]:not([data-file])') ?? document.querySelector(`[data-file-order][data-file="${project}"]`);
    if (!from?.dataset.fileOrder) return;
    const url = new URL(link.href);
    url.searchParams.set('list', from.dataset.fileOrder);
    link.href = url.href;
};

// pointerdown: a middle click and "open in a new tab" read the address before any click; click: the keyboard.
document.addEventListener('pointerdown', mark, true);
document.addEventListener('click', mark, true);
