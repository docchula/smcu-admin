import {router} from '@inertiajs/vue3';

const MESSAGE = 'ยังไม่ได้บันทึก ต้องการออกจากหน้านี้หรือไม่';

// Warns before leaving a page while getData() differs from what was last saved.
export function warnIfUnsaved(getData) {
    let saved = JSON.stringify(getData());
    const isDirty = () => JSON.stringify(getData()) !== saved;

    // Closing or refreshing the tab: the browser shows its own wording
    const onBeforeUnload = (event) => {
        if (isDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    };
    window.addEventListener('beforeunload', onBeforeUnload);

    // Links inside the app. Saving is not a GET visit, so it is never blocked.
    const removeListener = router.on('before', (event) => {
        if (event.detail.visit.method === 'get' && isDirty() && !window.confirm(MESSAGE)) {
            event.preventDefault();
        }
    });

    return {
        markSaved: () => {
            saved = JSON.stringify(getData());
        },
        stop: () => {
            window.removeEventListener('beforeunload', onBeforeUnload);
            removeListener();
        },
    };
}
