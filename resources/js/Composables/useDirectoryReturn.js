// True while the directory is the page right before the current officer profile.
let openedFromDirectory = false;

/**
 * "Back to directory" that goes back in history when the visitor came from the
 * directory, so their filters and scroll position return. Otherwise the link's
 * own href is followed.
 */
export function useDirectoryReturn() {
    const rememberDirectory = () => {
        openedFromDirectory = true;
    };

    const forgetDirectory = () => {
        openedFromDirectory = false;
    };

    const backToDirectory = (event) => {
        if (!openedFromDirectory || event.ctrlKey || event.metaKey || event.shiftKey) return;
        event.preventDefault();
        openedFromDirectory = false;
        window.history.back();
    };

    return { rememberDirectory, forgetDirectory, backToDirectory };
}
