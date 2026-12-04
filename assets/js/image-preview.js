(function () {
    var maxUploadSize = 3584 * 1024;
    var maxOriginalSize = 20 * 1024 * 1024;
    var maxSafeImagePixels = 12000000;

    function decodeImage(file) {
        if (typeof createImageBitmap === 'function') {
            return createImageBitmap(file).then(function (bitmap) {
                return {
                    image: bitmap,
                    width: bitmap.width,
                    height: bitmap.height,
                    dispose: function () { bitmap.close(); }
                };
            }).catch(function () {
                return decodeImageElement(file);
            });
        }

        return decodeImageElement(file);
    }

    function decodeImageElement(file) {
        var source = URL.createObjectURL(file);
        return new Promise(function (resolve, reject) {
            var image = new Image();
            image.onload = function () {
                resolve({
                    image: image,
                    width: image.naturalWidth,
                    height: image.naturalHeight,
                    dispose: function () { URL.revokeObjectURL(source); }
                });
            };
            image.onerror = function () {
                URL.revokeObjectURL(source);
                reject(new Error('The image could not be opened.'));
            };
            image.src = source;
        });
    }

    async function resizeProductImage(file) {
        var decoded = await decodeImage(file);
        try {
            var scale = Math.min(1, 1920 / Math.max(decoded.width, decoded.height));
            for (var attempt = 0; attempt < 8; attempt += 1) {
                var canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(decoded.width * scale));
                canvas.height = Math.max(1, Math.round(decoded.height * scale));
                var context = canvas.getContext('2d');
                if (!context) {
                    throw new Error('Image processing is unavailable.');
                }
                context.fillStyle = '#ffffff';
                context.fillRect(0, 0, canvas.width, canvas.height);
                context.drawImage(decoded.image, 0, 0, canvas.width, canvas.height);

                for (var quality = 0.86; quality >= 0.62; quality -= 0.12) {
                    var blob = await new Promise(function (resolve) {
                        canvas.toBlob(resolve, 'image/jpeg', quality);
                    });
                    if (blob && blob.size <= maxUploadSize) {
                        var filename = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                        return new File([blob], filename, {type: 'image/jpeg', lastModified: Date.now()});
                    }
                }
                scale *= 0.8;
            }
        } finally {
            decoded.dispose();
        }
        throw new Error('The photo could not be resized small enough.');
    }

    async function exceedsSafeImageDimensions(file) {
        var decoded = await decodeImage(file);
        try {
            return decoded.width * decoded.height > maxSafeImagePixels;
        } finally {
            decoded.dispose();
        }
    }

    document.querySelectorAll('[data-image-preview]').forEach(function (input) {
        var preview = document.querySelector(input.dataset.imagePreview);
        if (!preview) {
            return;
        }

        var originalSource = preview.src;
        var originalAlt = preview.alt;
        var previewUrl = null;
        var pdfPreview = input.dataset.pdfPreview ? document.querySelector(input.dataset.pdfPreview) : null;
        var clearPreviewButton = input.dataset.previewClear ? document.querySelector(input.dataset.previewClear) : null;
        var fileMeta = input.dataset.fileMeta ? document.querySelector(input.dataset.fileMeta) : null;
        var fileName = input.dataset.fileName ? document.querySelector(input.dataset.fileName) : null;
        var fileType = input.dataset.fileType ? document.querySelector(input.dataset.fileType) : null;
        var validationError = input.dataset.validationError ? document.querySelector(input.dataset.validationError) : null;

        function clearValidationError() {
            if (validationError) {
                validationError.textContent = '';
                validationError.hidden = true;
            }
        }

        function showValidationError(message) {
            input.setCustomValidity(message);
            if (validationError) {
                validationError.textContent = message;
                validationError.hidden = false;
            }
        }

        function showFileMeta(file, isPdf) {
            if (fileName) {
                fileName.textContent = file.name;
            }
            if (fileType) {
                fileType.textContent = isPdf ? 'PDF' : 'IMAGE';
            }
            if (fileMeta) {
                fileMeta.hidden = false;
            }
        }

        function resetPreview() {
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
                previewUrl = null;
            }
            preview.src = originalSource;
            preview.alt = originalAlt;
            preview.hidden = input.dataset.imagePreviewInitiallyHidden === 'true';
            if (pdfPreview) {
                pdfPreview.removeAttribute('href');
                pdfPreview.hidden = true;
            }
            if (clearPreviewButton) {
                clearPreviewButton.hidden = true;
            }
            if (fileName) {
                fileName.textContent = '';
            }
            if (fileType) {
                fileType.textContent = '';
            }
            if (fileMeta) {
                fileMeta.hidden = true;
            }
        }

        if (clearPreviewButton) {
            clearPreviewButton.addEventListener('click', function () {
                input.value = '';
                input.setCustomValidity('');
                clearValidationError();
                resetPreview();
                input.focus();
            });
        }

        input.addEventListener('invalid', function () {
            if (input.validity.valueMissing) {
                showValidationError('Select your payment proof file.');
            } else if (input.validationMessage) {
                showValidationError(input.validationMessage);
            }
        });

        input.addEventListener('change', async function () {
            var file = input.files && input.files[0];
            var resizeProductUpload = input.dataset.imageResize === 'true';
            var inputMaxUploadSize = Number(input.dataset.maxUploadSize) || maxUploadSize;
            input.setCustomValidity('');
            clearValidationError();
            if (!file) {
                resetPreview();
                return;
            }

            var isPdf = /\.pdf$/i.test(file.name) || file.type === 'application/pdf';
            if (file.size > (resizeProductUpload ? maxOriginalSize : inputMaxUploadSize)) {
                resetPreview();
                input.value = '';
                var maxSizeMb = (resizeProductUpload ? maxOriginalSize : inputMaxUploadSize) / (1024 * 1024);
                var sizeMessage = resizeProductUpload
                    ? 'Choose a photo smaller than 20 MB.'
                    : 'File must be ' + maxSizeMb.toFixed(1).replace(/\.0$/, '') + ' MB or smaller.';
                showValidationError(sizeMessage);
                input.reportValidity();
                return;
            }

            if (isPdf && input.dataset.allowPdf === 'true' && pdfPreview) {
                showFileMeta(file, true);
                if (previewUrl) {
                    URL.revokeObjectURL(previewUrl);
                }
                previewUrl = URL.createObjectURL(file);
                preview.hidden = true;
                pdfPreview.href = previewUrl;
                pdfPreview.textContent = 'Preview selected PDF: ' + file.name;
                pdfPreview.hidden = false;
                if (clearPreviewButton) {
                    clearPreviewButton.hidden = false;
                }
                return;
            }

            var isStandardImage = /^image\/(?:jpeg|png|webp)$/i.test(file.type)
                || /\.(?:jpe?g|png|webp)$/i.test(file.name);
            var isPhoneImage = resizeProductUpload
                && (/^image\/(?:heic|heif)/i.test(file.type) || /\.(?:heic|heif)$/i.test(file.name));
            if (!isStandardImage && !isPhoneImage) {
                resetPreview();
                input.value = '';
                showValidationError(input.dataset.allowPdf === 'true'
                    ? 'Choose a JPG, JPEG, PNG, WEBP image, or PDF.'
                    : 'Choose a JPG, JPEG, PNG, or WEBP image.');
                input.reportValidity();
                return;
            }

            var shouldResize = resizeProductUpload && (file.size > maxUploadSize || isPhoneImage);
            if (resizeProductUpload && !shouldResize) {
                try {
                    shouldResize = await exceedsSafeImageDimensions(file);
                } catch (error) {
                    resetPreview();
                    input.value = '';
                    showValidationError('This photo could not be opened. Choose a valid JPG, PNG, or WEBP image.');
                    input.reportValidity();
                    return;
                }
            }

            if (shouldResize) {
                input.setCustomValidity('Preparing photo for upload.');
                try {
                    file = await resizeProductImage(file);
                    var transfer = new DataTransfer();
                    transfer.items.add(file);
                    input.files = transfer.files;
                } catch (error) {
                    resetPreview();
                    input.value = '';
                    showValidationError(isPhoneImage
                        ? 'This phone photo could not be converted. Choose JPEG/PNG, or change your camera format to Most Compatible.'
                        : 'This photo could not be resized. Choose a smaller JPEG, PNG, or WEBP image.');
                    input.reportValidity();
                    return;
                }
            }

            input.setCustomValidity('');

            showFileMeta(file, false);
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
            }
            previewUrl = URL.createObjectURL(file);
            preview.src = previewUrl;
            preview.alt = 'Preview of selected image';
            preview.hidden = false;
            if (clearPreviewButton) {
                clearPreviewButton.hidden = false;
            }
        });
    });

    document.querySelectorAll('[data-image-previews]').forEach(function (input) {
        var preview = document.querySelector(input.dataset.imagePreviews);
        if (!preview) {
            return;
        }

        var previewUrls = [];
        var selectionVersion = 0;

        function clearPreviews() {
            previewUrls.forEach(function (url) {
                URL.revokeObjectURL(url);
            });
            previewUrls = [];
            while (preview.firstChild) {
                preview.removeChild(preview.firstChild);
            }
        }

        function rejectSelection(message) {
            clearPreviews();
            input.value = '';
            input.setCustomValidity(message);
            input.reportValidity();
        }

        input.addEventListener('change', async function () {
            var currentSelectionVersion = ++selectionVersion;
            clearPreviews();
            input.setCustomValidity('');
            var selectedFiles = Array.prototype.slice.call(input.files || []);
            if (selectedFiles.length > 5) {
                rejectSelection('Choose no more than 5 product photos at a time.');
                return;
            }

            var preparedFiles = [];
            var hasResizedFiles = false;
            for (var index = 0; index < selectedFiles.length; index += 1) {
                var file = selectedFiles[index];
                if (file.size > maxOriginalSize) {
                    rejectSelection('Choose photos smaller than 20 MB each.');
                    return;
                }

                var isStandardImage = /^image\/(?:jpeg|png|webp)$/i.test(file.type)
                    || /\.(?:jpe?g|png|webp)$/i.test(file.name);
                var isPhoneImage = /^image\/(?:heic|heif)/i.test(file.type)
                    || /\.(?:heic|heif)$/i.test(file.name);
                if (!isStandardImage && !isPhoneImage) {
                    rejectSelection('Choose JPG, JPEG, PNG, or WEBP photos.');
                    return;
                }

                if (input.dataset.imageResize === 'true' && (file.size > maxUploadSize || isPhoneImage)) {
                    try {
                        file = await resizeProductImage(file);
                        if (currentSelectionVersion !== selectionVersion) {
                            return;
                        }
                        hasResizedFiles = true;
                    } catch (error) {
                        if (currentSelectionVersion !== selectionVersion) {
                            return;
                        }
                        rejectSelection(isPhoneImage
                            ? 'A phone photo could not be converted. Choose JPEG/PNG, or change your camera format to Most Compatible.'
                            : 'A photo could not be resized. Choose a smaller JPEG, PNG, or WEBP image.');
                        return;
                    }
                }
                preparedFiles.push(file);
            }

            if (currentSelectionVersion !== selectionVersion) {
                return;
            }
            if (hasResizedFiles) {
                try {
                    var transfer = new DataTransfer();
                    preparedFiles.forEach(function (file) {
                        transfer.items.add(file);
                    });
                    input.files = transfer.files;
                } catch (error) {
                    rejectSelection('The selected photos could not be prepared for upload. Please try again.');
                    return;
                }
            }

            preparedFiles.forEach(function (file, index) {
                var image = document.createElement('img');
                var previewUrl = URL.createObjectURL(file);
                previewUrls.push(previewUrl);
                image.src = previewUrl;
                image.alt = 'Selected product photo ' + (index + 1);
                image.title = file.name;
                image.className = 'inventory-current-thumb';
                preview.appendChild(image);
            });
        });
    });
}());
