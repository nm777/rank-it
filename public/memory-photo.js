const photoPicker = document.querySelector('[data-photo-picker]');
const photoInput = photoPicker.querySelector('input[type="file"]');
const openPhoto = photoPicker.querySelector('[data-photo-open]');
const selectedPhoto = photoPicker.querySelector('[data-selected-photo]');
const photoNames = photoPicker.querySelector('[data-photo-names]');
const clearPhoto = photoPicker.querySelector('[data-photo-clear]');
const memorySubmit = photoPicker.querySelector('[data-memory-submit]');
const memorySubmitLabel = memorySubmit?.querySelector('[data-memory-submit-label]');

function updateMemorySubmitLabel() {
    if (memorySubmitLabel && !memorySubmit.disabled) {
        memorySubmitLabel.textContent = photoInput.files.length ? 'Save memory' : 'Submit';
    }
}

function updateSelectedPhoto() {
    const files = Array.from(photoInput.files);
    const items = files.map(file => {
        const item = document.createElement('li');
        item.textContent = file.name;
        return item;
    });
    photoNames.replaceChildren(...items);
    selectedPhoto.hidden = files.length === 0;
    updateMemorySubmitLabel();
}

if (memorySubmit) {
    const memorySubmitSpinner = memorySubmit.querySelector('.submit-spinner');

    memorySubmit.form.addEventListener('submit', event => {
        if (memorySubmit.disabled) {
            event.preventDefault();
            return;
        }

        memorySubmit.disabled = true;
        memorySubmitSpinner.hidden = false;
        memorySubmitLabel.textContent = 'Processing…';
    });
    window.addEventListener('pageshow', () => {
        memorySubmit.disabled = false;
        memorySubmitSpinner.hidden = true;
        updateMemorySubmitLabel();
    });
}

photoInput.hidden = true;
openPhoto.hidden = false;
openPhoto.addEventListener('click', () => photoInput.click());
photoInput.addEventListener('invalid', event => {
    event.preventDefault();
    openPhoto.focus();
    photoInput.click();
});
photoInput.addEventListener('change', updateSelectedPhoto);
clearPhoto.addEventListener('click', () => {
    photoInput.value = '';
    updateSelectedPhoto();
    openPhoto.focus();
});
window.addEventListener('pageshow', updateSelectedPhoto);
updateSelectedPhoto();
