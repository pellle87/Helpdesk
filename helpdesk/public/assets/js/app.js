/**
 * Helpdesk - klientlogik (jQuery)
 */
(function ($) {

    // ------------------------------------------------------------------
    // Översättning. Ordlistan skrivs ut av layout.php i #i18n när
    // språket inte är svenska. Svenska texten är nyckeln, precis som i PHP.
    // ------------------------------------------------------------------

    var i18n = {};

    try {
        var i18nElement = document.getElementById('i18n');
        i18n = i18nElement ? JSON.parse(i18nElement.textContent) : {};
    } catch (e) {
        i18n = {};
    }

    function t(text, vars) {
        var result = Object.prototype.hasOwnProperty.call(i18n, text) ? i18n[text] : text;

        if (vars) {
            Object.keys(vars).forEach(function (key) {
                result = result.split('{' + key + '}').join(String(vars[key]));
            });
        }

        return result;
    }

    'use strict';

    var csrfToken = $('meta[name="csrf-token"]').attr('content');
    var baseUrl   = $('meta[name="base-url"]').attr('content');

    // Skicka CSRF-token med alla AJAX-anrop
    $.ajaxSetup({
        headers: { 'X-CSRF-Token': csrfToken }
    });

    /**
     * POST till api.php och returnera ett jQuery-promise.
     */
    // ------------------------------------------------------------------
    // Dialoger i helpdeskens stil i stället för webbläsarens confirm/alert
    // ------------------------------------------------------------------

    /**
     * Visa en dialog. Returnerar ett löfte som blir true (OK) eller false (Avbryt/Escape).
     * options: { ok: 'Ta bort', cancel: 'Avbryt', danger: true, alert: false }
     */
    function uiDialog(message, options) {
        options = options || {};

        var deferred = $.Deferred();
        var dialog   = document.createElement('dialog');
        var $dialog  = $(dialog).addClass('dialog ui-dialog');
        var $text    = $('<p class="ui-dialog-text">').text(message);
        var $actions = $('<div class="form-actions">');
        var $ok      = $('<button type="button" class="btn">')
            .addClass(options.danger ? 'btn-danger' : 'btn-primary')
            .text(options.ok || (options.alert ? 'OK' : t('Ja')));

        if (!options.alert) {
            $actions.append($('<button type="button" class="btn ui-dialog-cancel">').text(options.cancel || t('Avbryt')));
        }

        $actions.append($ok);
        $dialog.append($text, $actions).appendTo('body');

        function close(result) {
            if (dialog.open) {
                dialog.close();
            }

            $dialog.remove();
            deferred.resolve(result);
        }

        $ok.on('click', function () {
            close(true);
        });

        $dialog.find('.ui-dialog-cancel').on('click', function () {
            close(false);
        });

        // Escape stänger utan att bekräfta
        dialog.addEventListener('cancel', function (e) {
            e.preventDefault();
            close(!!options.alert);
        });

        dialog.showModal();
        $ok.trigger('focus');

        return deferred.promise();
    }

    function uiConfirm(message, options) {
        options = options || {};

        var isDelete = /^(ta bort|radera|delete|remove)/i.test($.trim(message));

        // Borttagning får en röd knapp med texten "Ta bort"
        if (options.danger === undefined) {
            options.danger = isDelete;
        }

        if (!options.ok && isDelete) {
            options.ok = t('Ta bort');
        }

        return uiDialog(message, options);
    }

    function uiAlert(message) {
        return uiDialog(message, { alert: true });
    }

    // Även kod utanför den här filen får samma dialoger
    window.uiConfirm = uiConfirm;
    window.uiAlert   = uiAlert;

    function api(action, data) {
        return $.ajax({
            url: baseUrl + '/api.php?action=' + encodeURIComponent(action),
            method: 'POST',
            data: data,
            dataType: 'json'
        }).fail(function (xhr) {
            var message = (xhr.responseJSON && xhr.responseJSON.error) || t('Något gick fel. Försök igen.');
            uiAlert(message);
        });
    }

    function escapeHtml(text) {
        return $('<div>').text(text == null ? '' : text).html();
    }

    // ---------------------------------------------------------
    // Allmänt
    // ---------------------------------------------------------

    // Mobilmeny
    $('.menu-toggle').on('click', function () {
        $('.topbar').toggleClass('open');
    });

    // Klickbara tabellrader
    $(document).on('click', 'tr.clickable', function (e) {
        if ($(e.target).closest('a, button, input, select').length === 0) {
            window.location = $(this).data('href');
        }
    });

    // Bekräftelse före formulär skickas. Efter OK skickas formuläret igen
    // med samma knapp, så att knappens namn och värde följer med.
    $(document).on('submit', 'form.confirm', function (e) {
        var form      = this;
        var submitter = e.originalEvent && e.originalEvent.submitter;

        if ($(form).data('confirmed')) {
            $(form).removeData('confirmed');
            return;
        }

        e.preventDefault();
        e.stopImmediatePropagation();

        uiConfirm($(form).data('confirm') || t('Är du säker?'), {
            danger: $(submitter || form).is('.btn-danger') || undefined
        }).done(function (ok) {
            if (!ok) {
                return;
            }

            $(form).data('confirmed', true);

            if (form.requestSubmit) {
                form.requestSubmit(submitter || undefined);
            } else {
                form.submit();
            }
        });
    });

    // Uppdatering: visa förlopp och lås knapparna (efter ev. bekräftelse)
    $(document).on('submit', '.update-form', function (e) {
        if (e.isDefaultPrevented()) {
            return;
        }

        var action = $(this).find('input[name="action"]').val();

        if (action === 'update' || action === 'upload') {
            $('#update-progress').prop('hidden', false);
        }

        $('.update-form button').prop('disabled', true);
    });

    // Tema: bläddra mellan alla teman (listan kommer från themes() i PHP via data-themes)
    $('.theme-toggle').on('click', function () {
        var $btn   = $(this);
        var themes = $btn.data('themes') || { auto: '', light: '', dark: '' };
        var order  = Object.keys(themes);
        var next   = order[(order.indexOf($btn.attr('data-theme')) + 1) % order.length];

        $('html').attr('data-theme', next);

        // Alla teman utom "följ systemet" och ljust bygger på de mörka grundfärgerna
        if (next === 'auto') {
            $('html').removeAttr('data-scheme');
        } else {
            $('html').attr('data-scheme', next === 'light' ? 'light' : 'dark');
        }

        $btn.attr('data-theme', next);
        $btn.find('.theme-label').text(t('Tema: {name}').replace('{name}', themes[next]));

        api('set_theme', { theme: next });
    });

    // ---------------------------------------------------------
    // Bildvisare: bilder i ärenden, kommentarer och instruktioner
    // öppnas i en ruta. Finns flera bilder på sidan går det att
    // bläddra med pilknapparna, piltangenterna eller att svepa.
    // ---------------------------------------------------------
    var lightbox = {
        $overlay: null,
        images: [],
        index: 0,
        opener: null
    };

    function lightboxImages() {
        var seen = {};
        var images = [];

        $('a.lightbox').each(function () {
            var href = $(this).attr('href');

            if (!href || seen[href]) {
                return;
            }

            seen[href] = true;
            images.push({
                href: href,
                caption: $(this).attr('title') || $(this).find('img').attr('alt') || ''
            });
        });

        return images;
    }

    function lightboxShow(index) {
        var count = lightbox.images.length;
        var image;

        lightbox.index = (index + count) % count;
        image = lightbox.images[lightbox.index];

        lightbox.$overlay.find('.lightbox-image').attr('src', image.href).attr('alt', image.caption);
        lightbox.$overlay.find('.lightbox-caption').text(image.caption);
        lightbox.$overlay.find('.lightbox-counter').text(count > 1 ? (lightbox.index + 1) + ' / ' + count : '');
        lightbox.$overlay.find('.lightbox-original').attr('href', image.href);
    }

    function lightboxClose() {
        if (!lightbox.$overlay) {
            return;
        }

        lightbox.$overlay.remove();
        lightbox.$overlay = null;
        $('body').removeClass('lightbox-open');

        if (lightbox.opener) {
            lightbox.opener.focus();
        }
    }

    function lightboxOpen(href, opener) {
        var startX = null;
        var $overlay;

        lightbox.images = lightboxImages();
        lightbox.opener = opener;

        $overlay = $(
            '<div class="lightbox-overlay" role="dialog" aria-modal="true">' +
                '<div class="lightbox-top">' +
                    '<span class="lightbox-counter"></span>' +
                    '<a class="lightbox-original" target="_blank" rel="noopener"></a>' +
                    '<button type="button" class="lightbox-close">&times;</button>' +
                '</div>' +
                '<button type="button" class="lightbox-nav lightbox-prev">&#8249;</button>' +
                '<figure class="lightbox-figure">' +
                    '<img class="lightbox-image" alt="">' +
                    '<figcaption class="lightbox-caption"></figcaption>' +
                '</figure>' +
                '<button type="button" class="lightbox-nav lightbox-next">&#8250;</button>' +
            '</div>'
        );

        $overlay.attr('aria-label', t('Bildvisare'));
        $overlay.find('.lightbox-original').text(t('Öppna original'));
        $overlay.find('.lightbox-close').attr({ 'aria-label': t('Stäng'), title: t('Stäng') });
        $overlay.find('.lightbox-prev').attr({ 'aria-label': t('Föregående bild'), title: t('Föregående bild') });
        $overlay.find('.lightbox-next').attr({ 'aria-label': t('Nästa bild'), title: t('Nästa bild') });

        if (lightbox.images.length < 2) {
            $overlay.addClass('single');
        }

        lightbox.$overlay = $overlay.appendTo('body');
        $('body').addClass('lightbox-open');

        lightboxShow(Math.max(0, lightbox.images.findIndex(function (image) {
            return image.href === href;
        })));

        $overlay.find('.lightbox-close').trigger('focus');

        // Klick utanför bilden stänger
        $overlay.on('click', function (e) {
            if (e.target === this || $(e.target).is('.lightbox-figure')) {
                lightboxClose();
            }
        });

        $overlay.on('click', '.lightbox-close', lightboxClose);

        $overlay.on('click', '.lightbox-prev', function () {
            lightboxShow(lightbox.index - 1);
        });

        $overlay.on('click', '.lightbox-next', function () {
            lightboxShow(lightbox.index + 1);
        });

        // Svep åt sidan på mobil
        $overlay.on('touchstart', function (e) {
            startX = e.originalEvent.touches[0].clientX;
        });

        $overlay.on('touchend', function (e) {
            var dx;

            if (startX === null || lightbox.images.length < 2) {
                return;
            }

            dx = e.originalEvent.changedTouches[0].clientX - startX;
            startX = null;

            if (Math.abs(dx) > 50) {
                lightboxShow(lightbox.index + (dx < 0 ? 1 : -1));
            }
        });
    }

    $(document).on('click', 'a.lightbox', function (e) {
        // Ctrl/Cmd-klick öppnar fortfarande bilden i en ny flik
        if (e.ctrlKey || e.metaKey || e.shiftKey) {
            return;
        }

        e.preventDefault();
        lightboxOpen($(this).attr('href'), this);
    });

    $(document).on('keydown', function (e) {
        if (!lightbox.$overlay) {
            return;
        }

        if (e.key === 'Escape') {
            lightboxClose();
        } else if (e.key === 'ArrowLeft' && lightbox.images.length > 1) {
            e.preventDefault();
            lightboxShow(lightbox.index - 1);
        } else if (e.key === 'ArrowRight' && lightbox.images.length > 1) {
            e.preventDefault();
            lightboxShow(lightbox.index + 1);
        }
    });

    // ---------------------------------------------------------
    // Filuppladdning: klick, dra och släpp, klistra in bilder
    // ---------------------------------------------------------

    /**
     * Lägg till filer i en <input type="file"> med DataTransfer.
     */
    function addFiles(input, newFiles) {
        var dt = new DataTransfer();
        var i;

        for (i = 0; i < input.files.length; i++) {
            dt.items.add(input.files[i]);
        }
        for (i = 0; i < newFiles.length; i++) {
            dt.items.add(newFiles[i]);
        }

        input.files = dt.files;
        renderFileList(input);
    }

    function removeFile(input, index) {
        var dt = new DataTransfer();

        for (var i = 0; i < input.files.length; i++) {
            if (i !== index) {
                dt.items.add(input.files[i]);
            }
        }

        input.files = dt.files;
        renderFileList(input);
    }

    function renderFileList(input) {
        var $list = $(input).closest('.dropzone').find('.file-list').empty();

        $.each(input.files, function (index, file) {
            var size = file.size > 1048576
                ? (file.size / 1048576).toFixed(1) + t(' MB')
                : Math.ceil(file.size / 1024) + ' kB';

            $list.append(
                '<li><span>' + escapeHtml(file.name) + ' <span class="muted">(' + size + ')</span></span>' +
                '<span class="remove-file" data-index="' + index + '" title="Ta bort">&times;</span></li>'
            );
        });
    }

    $(document).on('click', '.dropzone', function (e) {
        if ($(e.target).closest('.remove-file, input').length === 0) {
            $(this).find('input[type="file"]')[0].click();
        }
    });

    $(document).on('click', '.remove-file', function (e) {
        e.stopPropagation();
        var input = $(this).closest('.dropzone').find('input[type="file"]')[0];
        removeFile(input, parseInt($(this).data('index'), 10));
    });

    $(document).on('change', '.dropzone input[type="file"]', function () {
        renderFileList(this);
    });

    $(document).on('dragover dragenter', '.dropzone', function (e) {
        e.preventDefault();
        $(this).addClass('dragover');
    });

    $(document).on('dragleave drop', '.dropzone', function () {
        $(this).removeClass('dragover');
    });

    $(document).on('drop', '.dropzone', function (e) {
        e.preventDefault();
        var files = e.originalEvent.dataTransfer.files;
        addFiles($(this).find('input[type="file"]')[0], files);
    });

    // Klistra in skärmdumpar direkt i textfältet
    $(document).on('paste', '.paste-target', function (e) {
        var items = (e.originalEvent.clipboardData || {}).items || [];
        var files = [];

        for (var i = 0; i < items.length; i++) {
            if (items[i].kind === 'file' && items[i].type.indexOf('image/') === 0) {
                var blob = items[i].getAsFile();
                var ext  = blob.type.split('/')[1] || 'png';
                var name = 'skarmdump-' + new Date().toISOString().replace(/[:.]/g, '-') + '.' + ext;

                files.push(new File([blob], name, { type: blob.type }));
            }
        }

        if (files.length) {
            e.preventDefault();
            var input = $(this).closest('form').find('.dropzone input[type="file"]')[0];
            addFiles(input, files);
        }
    });

    // ---------------------------------------------------------
    // Ärendesidan
    // ---------------------------------------------------------

    var $ticketPage = $('.ticket-page');
    var ticketId    = $ticketPage.data('ticket-id');

    // Skicka kommentar
    $('#comment-form').on('submit', function (e) {
        e.preventDefault();

        var $form   = $(this);
        var $button = $form.find('button[type="submit"]');
        var data    = new FormData(this);

        $button.prop('disabled', true).text(t('Skickar...'));

        $.ajax({
            url: baseUrl + '/api.php?action=add_comment',
            method: 'POST',
            data: data,
            processData: false,
            contentType: false,
            dataType: 'json'
        }).done(function () {
            // Ladda om sidan så att status, tidslinje och bilagor uppdateras
            $form.trigger('reset');
            window.location.reload();
        }).fail(function (xhr) {
            uiAlert((xhr.responseJSON && xhr.responseJSON.error) || t('Kunde inte spara kommentaren.'));
            $button.prop('disabled', false).text(t('Skicka'));

            // Nästa försök är ett vanligt svar, om man inte väljer "Skicka och lös" igen
            $form.find('input[name="set_status"], input[name="resolution_code"]').val('');
        });
    });

    // Ctrl+Enter skickar kommentaren
    $('#comment-form textarea').on('keydown', function (e) {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
            $('#comment-form').trigger('submit');
        }
    });

    // ---------------------------------------------------------
    // Lösa och stänga: orsak och lösning krävs
    // ---------------------------------------------------------

    var resolveDialog  = document.getElementById('resolve-dialog');
    var $statusSelect  = $('.ticket-field[data-field="status"]');
    var previousStatus = $statusSelect.val();

    // Ej avbockade punkter på checklistan
    function checklistOpenCount() {
        return $('.checklist-card .checklist-check').not(':checked').length;
    }

    function checklistBlocked() {
        var open = checklistOpenCount();

        if (open === 0) {
            return false;
        }

        uiAlert(open === 1
            ? t('Checklistan måste vara klar innan ärendet kan lösas. 1 punkt återstår.')
            : t('Checklistan måste vara klar innan ärendet kan lösas. {count} punkter återstår.', { count: open }));

        return true;
    }

    var resolveWithReply = false;

    function setResolveMode(withReply) {
        resolveWithReply = withReply;

        $('.resolve-reply-hint').prop('hidden', !withReply);

        // toggle() i stället för hidden: formulärets CSS visar alltid etiketter
        $('.resolve-text-label, #resolve-text').toggle(!withReply);
        $('#resolve-text').prop('required', !withReply);
    }

    function openResolveDialog(status) {
        if (!resolveDialog) {
            return;
        }

        if (checklistBlocked()) {
            $statusSelect.val(previousStatus);
            return;
        }

        var $form = $('#resolve-form');

        $form.find('input[name="status"]').val(status);
        $('#resolve-title').text(status === 'closed' ? t('Stäng ärendet') : t('Lös ärendet'));
        $('#resolve-submit').text(status === 'closed' ? t('Stäng ärendet') : t('Markera som löst'));

        resolveDialog.showModal();
        $form.find('select, textarea').first().trigger('focus');
    }

    $('#resolve-cancel').on('click', function () {
        $statusSelect.val(previousStatus);
        resolveDialog.close();
    });

    // Stängs dialogen utan att sparas återställs statuslistan
    $(resolveDialog).on('close', function () {
        if (!resolveDialog.dataset.saved) {
            $statusSelect.val(previousStatus);
        }

        setResolveMode(false);
        delete resolveDialog.dataset.saved;
    });

    $('#resolve-form').on('submit', function (e) {
        e.preventDefault();

        var $form  = $(this);
        var isUser = $form.find('select[name="resolution_code"]').length === 0;
        var action = isUser ? 'resolve_own' : 'resolve';

        // Skicka och lös: svaret skickas med status Löst och vald orsak
        if (resolveWithReply) {
            var $reply = $('#comment-form');

            $reply.find('input[name="set_status"]').val($form.find('input[name="status"]').val());
            $reply.find('input[name="resolution_code"]').val($form.find('select[name="resolution_code"]').val());
            resolveDialog.dataset.saved = '1';
            resolveDialog.close();
            $reply.trigger('submit');
            return;
        }

        api(action, {
            ticket_id: ticketId,
            status: $form.find('input[name="status"]').val(),
            resolution_code: $form.find('select[name="resolution_code"]').val() || '',
            resolution_text: $form.find('textarea[name="resolution_text"]').val()
        }).done(function () {
            resolveDialog.dataset.saved = '1';
            resolveDialog.close();
            window.location.reload();
        });
    });

    // Användaren markerar sitt ärende som löst
    $('.close-own').on('click', function () {
        openResolveDialog('resolved');
    });

    // "Skicka och lös": svaret blir lösningen, dialogen frågar bara efter orsak.
    // Är svaret tomt används den vanliga dialogen där lösningen skrivs.
    $('.reply-resolve').on('click', function () {
        var $form    = $('#comment-form');
        var hasReply = $.trim($form.find('textarea[name="body"]').val() || '') !== '';

        if (!hasReply) {
            setResolveMode(false);
            openResolveDialog('resolved');
            return;
        }

        $form.find('input[name="internal"]').prop('checked', false);
        setResolveMode(true);
        openResolveDialog('resolved');
    });

    // Ändra status, prioritet, handläggare eller kategori
    $('.ticket-field').on('change', function () {
        var field = $(this).data('field');
        var value = $(this).val();

        if (field === 'status' && (value === 'resolved' || value === 'closed')) {
            openResolveDialog(value);
            return;
        }

        api('update_field', {
            ticket_id: ticketId,
            field: $(this).data('field'),
            value: $(this).val()
        }).done(function () {
            window.location.reload();
        });
    });

    // Ta ärendet själv
    $('.take-ticket').on('click', function () {
        api('update_field', {
            ticket_id: ticketId,
            field: 'assigned_to',
            value: $(this).data('user')
        }).done(function () {
            window.location.reload();
        });
    });


    // Deltagare
    $('#participant-form').on('submit', function (e) {
        e.preventDefault();

        api('add_participant', {
            ticket_id: ticketId,
            email: $(this).find('input[name="email"]').val()
        }).done(function () {
            window.location.reload();
        });
    });

    $('.remove-participant').on('click', function () {
        var userId = $(this).data('user');

        uiConfirm(t('Ta bort deltagaren från ärendet?')).done(function (ok) {
            if (!ok) {
                return;
            }

            api('remove_participant', {
                ticket_id: ticketId,
                user_id: userId
            }).done(function () {
                window.location.reload();
            });
        });
    });

    // ---------------------------------------------------------
    // Valbara förslag i textfält (ersätter webbläsarens datalist,
    // som inte går att styla). Visas vid fokus och filtreras när man skriver.
    // ---------------------------------------------------------

    $('input.combo').each(function () {
        var $input  = $(this);
        var options = [];
        var $list   = $('<ul class="autocomplete-list combo-list"></ul>').hide().appendTo('body');
        var active  = -1;

        try {
            options = JSON.parse($input.attr('data-options') || '[]');
        } catch (e) {
            options = [];
        }

        function position() {
            var offset = $input.offset();

            $list.css({
                top: offset.top + $input.outerHeight() + 2,
                left: offset.left,
                width: $input.outerWidth()
            });
        }

        // showAll: vid klick visas alla alternativ, när man skriver filtreras de
        function render(showAll) {
            var term    = showAll === true ? '' : $input.val().trim();
            var lower   = term.toLowerCase();
            var matches = options.filter(function (option) {
                return lower === '' || option.toLowerCase().indexOf(lower) !== -1;
            });

            $list.empty();
            active = -1;

            var current = $input.val().trim().toLowerCase();

            $.each(matches, function (_, option) {
                // Texten i ett eget element: raderna i listan staplar sina barn på höjden
                $('<li></li>')
                    .html('<span>' + highlight(option, term) + '</span>')
                    .data('value', option)
                    .toggleClass('selected', option.toLowerCase() === current)
                    .appendTo($list);
            });

            var exact = options.some(function (option) {
                return option.toLowerCase() === lower;
            });

            if (term !== '' && !exact) {
                $('<li class="ac-create"></li>')
                    .html('<span>+ ' + escapeHtml(t('Ny')) + ': <strong>' + escapeHtml(term) + '</strong></span>')
                    .data('value', term)
                    .appendTo($list);
            }

            if (!$list.children().length) {
                $list.hide();
                return;
            }

            position();
            $list.show();
        }

        function choose($item) {
            $input.val($item.data('value'));
            $list.hide();
        }

        $input.on('focus click', function () {
            render(true);
        });

        $input.on('input', function () {
            render(false);
        });

        $input.on('keydown', function (e) {
            var $items = $list.children('li');

            if (!$list.is(':visible') || !$items.length) {
                return;
            }

            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                active = (active + (e.key === 'ArrowDown' ? 1 : -1) + $items.length) % $items.length;
                $items.removeClass('active').eq(active).addClass('active');
            } else if (e.key === 'Enter' && active >= 0) {
                e.preventDefault();
                choose($items.eq(active));
            } else if (e.key === 'Escape') {
                $list.hide();
            }
        });

        $list.on('mousedown', 'li', function (e) {
            e.preventDefault();
            choose($(this));
        });

        $input.on('blur', function () {
            setTimeout(function () {
                $list.hide();
            }, 150);
        });
    });

    // ---------------------------------------------------------
    // Användarlista för e-postfält (operatörer)
    // Visas när fältet får fokus och filtreras för varje tecken.
    // Finns inte adressen erbjuds "Skapa ny användare".
    // ---------------------------------------------------------

    function highlight(text, term) {
        var safe = escapeHtml(text);

        if (!term) {
            return safe;
        }

        var index = text.toLowerCase().indexOf(term.toLowerCase());

        if (index < 0) {
            return safe;
        }

        return escapeHtml(text.slice(0, index))
            + '<mark>' + escapeHtml(text.slice(index, index + term.length)) + '</mark>'
            + escapeHtml(text.slice(index + term.length));
    }

    function looksLikeEmail(value) {
        return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value);
    }

    $('.user-autocomplete').each(function () {
        var $input   = $(this);
        var $list    = $('<ul class="autocomplete-list"></ul>').hide().appendTo('body');
        var timer    = null;
        var request  = null;
        var active   = -1;

        function position() {
            var offset = $input.offset();

            $list.css({
                top: offset.top + $input.outerHeight(),
                left: offset.left,
                width: $input.outerWidth()
            });
        }

        function setActive(index) {
            var $items = $list.children('li');

            if (!$items.length) {
                return;
            }

            active = (index + $items.length) % $items.length;
            $items.removeClass('active').eq(active).addClass('active');
        }

        function choose($item) {
            $input.val($item.data('email'));
            $list.hide();
            $input.trigger('change');
        }

        function render(users, term) {
            $list.empty();
            active = -1;

            $.each(users, function (_, user) {
                $('<li></li>')
                    .html(
                        '<span class="ac-name">' + highlight(user.name, term) + '</span>'
                        + '<span class="ac-email">' + highlight(user.email, term) + '</span>'
                    )
                    .data('email', user.email)
                    .appendTo($list);
            });

            var exact = users.some(function (user) {
                return user.email.toLowerCase() === term.toLowerCase();
            });

            if (looksLikeEmail(term) && !exact) {
                $('<li class="ac-create"></li>')
                    .html(escapeHtml(t('+ Skapa ny användare:')) + ' <strong>' + escapeHtml(term) + '</strong>')
                    .data('email', term)
                    .appendTo($list);
            }

            if (!$list.children().length) {
                $('<li class="ac-empty"></li>').text(t('Ingen träff. Skriv hela e-postadressen för att skapa en ny användare.')).appendTo($list);
            }

            position();
            $list.show();
        }

        function search() {
            var term = $input.val().trim();

            clearTimeout(timer);

            timer = setTimeout(function () {
                if (request) {
                    request.abort();
                }

                request = $.getJSON(baseUrl + '/api.php', { action: 'search_users', q: term }, function (res) {
                    // Svaret gäller bara om fältet inte har ändrats under tiden
                    if ($input.val().trim() === term && $input.is(':focus')) {
                        render(res.users || [], term);
                    }
                });
            }, 120);
        }

        $input.on('focus input', search);

        $input.on('keydown', function (e) {
            if (!$list.is(':visible')) {
                if (e.key === 'ArrowDown') {
                    search();
                }
                return;
            }

            if (e.key === 'ArrowDown') {
                e.preventDefault();
                setActive(active + 1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                setActive(active - 1);
            } else if (e.key === 'Enter' && active >= 0) {
                e.preventDefault();
                choose($list.children('li').eq(active));
            } else if (e.key === 'Escape') {
                $list.hide();
            }
        });

        $list.on('mousedown', 'li', function (e) {
            e.preventDefault();

            if (!$(this).hasClass('ac-empty')) {
                choose($(this));
            }
        });

        $input.on('blur', function () {
            setTimeout(function () {
                $list.hide();
            }, 150);
        });

        $(window).on('resize', function () {
            if ($list.is(':visible')) {
                position();
            }
        });
    });

    // ---------------------------------------------------------
    // Beställningssidan
    // ---------------------------------------------------------

    function updateCart() {
        var $cart = $('#cart-list').empty();
        var count = 0;

        $('.catalog-item').each(function () {
            var $item = $(this);
            var qty   = parseInt($item.find('.qty-input').val(), 10) || 0;

            $item.toggleClass('selected', qty > 0);
            $item.find('.item-note').prop('hidden', qty <= 0);

            if (qty > 0) {
                count++;
                $cart.append(
                    '<li><span>' + escapeHtml($item.data('name')) + '</span><strong>' + qty + ' st</strong></li>'
                );
            }
        });

        if (count === 0) {
            $cart.append($('<li class="muted">').text(t('Inget valt ännu.')));
        }

        // Mobil: visa raden längst ner när något är valt
        $('.order-mobile-bar').prop('hidden', count === 0);
        $('#order-mobile-count').text(count + (count === 1 ? ' artikel vald' : ' artiklar valda'));
    }

    $('.qty-btn').on('click', function () {
        var $input = $(this).siblings('.qty-input');
        var max    = parseInt($input.attr('max'), 10) || 99;
        var value  = (parseInt($input.val(), 10) || 0) + parseInt($(this).data('step'), 10);

        $input.val(Math.max(0, Math.min(max, value)));
        updateCart();
    });

    $('.qty-input').on('input change', updateCart);

    if ($('#order-form').length) {
        updateCart();
    }

    // ---------------------------------------------------------
    // Att göra
    // ---------------------------------------------------------

    /**
     * Ladda om punkterna och antalet i menyn utan att ladda om hela sidan.
     */
    function reloadTodos() {
        var $panel = $('#todo-items');
        var open   = $panel.find('details.todo-done').prop('open');

        $.get(window.location.href, function (html) {
            var $page = $('<div>').append($.parseHTML(html));

            $panel.html($page.find('#todo-items').html());
            $panel.find('details.todo-done').prop('open', open);
            $('.todo-lists').html($page.find('.todo-lists').html());
            $('.mainnav').html($page.find('.mainnav').html());
        });
    }

    $('#todo-add').on('submit', function (e) {
        e.preventDefault();

        var $form  = $(this);
        var $title = $form.find('input[name="title"]');

        api('todo_add', {
            list_id: $form.data('list'),
            title: $title.val(),
            due_date: $form.find('input[name="due_date"]').val(),
            assigned_to: $form.find('select[name="assigned_to"]').val() || ''
        }).done(function () {
            $title.val('').trigger('focus');
            $form.find('input[name="due_date"]').val('');
            reloadTodos();
        });
    });

    $(document).on('change', '.todo-toggle', function () {
        var $item = $(this).closest('.todo-item');

        $item.toggleClass('done', this.checked);

        api('todo_toggle', { id: $item.data('id') }).done(function () {
            setTimeout(reloadTodos, 250);
        });
    });

    $(document).on('click', '.todo-delete', function () {
        var $item = $(this).closest('.todo-item');

        api('todo_delete', { id: $item.data('id') }).done(function () {
            $item.fadeOut(150, reloadTodos);
        });
    });

    $('#edit-list-toggle').on('click', function () {
        var $edit = $('#edit-list');
        $edit.prop('hidden', !$edit.prop('hidden'));
    });

    // ---------------------------------------------------------
    // Instruktioner: editor
    // ---------------------------------------------------------

    var $kbBody = $('#kb-body');

    /**
     * Infoga text vid markören. Med "line" läggs prefixet först på raden.
     */
    function kbInsert(before, after, line) {
        var area  = $kbBody[0];
        var start = area.selectionStart;
        var end   = area.selectionEnd;
        var value = area.value;

        if (line) {
            var lineStart = value.lastIndexOf('\n', start - 1) + 1;
            area.value = value.slice(0, lineStart) + before + value.slice(lineStart);
            area.selectionStart = area.selectionEnd = start + before.length;
        } else {
            var selected = value.slice(start, end);
            area.value = value.slice(0, start) + before + selected + after + value.slice(end);
            area.selectionStart = start + before.length;
            area.selectionEnd   = start + before.length + selected.length;
        }

        area.focus();
    }

    function kbUploadImages(files) {
        $.each(files, function (_, file) {
            if (file.type.indexOf('image/') !== 0) {
                return;
            }

            var data = new FormData();
            data.append('image', file);

            var placeholder = '[laddar upp ' + file.name + '...]';
            kbInsert('\n' + placeholder + '\n', '', false);

            $.ajax({
                url: baseUrl + '/api.php?action=kb_upload',
                method: 'POST',
                data: data,
                processData: false,
                contentType: false,
                dataType: 'json'
            }).done(function (res) {
                $kbBody.val($kbBody.val().replace(placeholder, res.tag));
            }).fail(function (xhr) {
                $kbBody.val($kbBody.val().replace(placeholder, ''));
                uiAlert((xhr.responseJSON && xhr.responseJSON.error) || t('Bilden kunde inte laddas upp.'));
            });
        });
    }

    // ---------------------------------------------------------
    // Instruktioner: bildbibliotek
    // Används i dialogen i editorn (med onSelect) och på sidan Bilder.
    // ---------------------------------------------------------

    function formatBytes(bytes) {
        if (bytes >= 1048576) {
            return (bytes / 1048576).toFixed(1).replace('.', ',') + t(' MB');
        }

        return Math.max(1, Math.round(bytes / 1024)) + ' kB';
    }

    function kbLibrary($root, options) {
        options = options || {};

        var images = [];
        var $grid  = $root.find('.kb-library-grid');
        var filter = $root.find('.kb-library-filter').val() || 'all';

        // Bilder som står i texten som redigeras räknas som använda, även osparade
        function usedHere() {
            var used = {};
            var text = $kbBody.length ? $kbBody.val() : '';
            var re   = /\[bild:(\d+)\]/g;
            var m;

            while ((m = re.exec(text)) !== null) {
                used[m[1]] = true;
            }

            return used;
        }

        function render() {
            var here    = usedHere();
            var visible = images.filter(function (image) {
                var unused = !image.used_in.length && !here[image.id];

                return filter === 'all' || (filter === 'unused' && unused);
            });
            var unusedCount = images.filter(function (image) {
                return !image.used_in.length && !here[image.id];
            }).length;

            $root.find('.kb-library-count').text(
                t('{count} bilder, {unused} oanvända', { count: images.length, unused: unusedCount })
            );
            $root.find('.kb-library-delete-unused').prop('disabled', unusedCount === 0);

            $grid.empty();

            if (!visible.length) {
                $grid.append($('<p class="muted">').text(
                    images.length ? t('Inga oanvända bilder.') : t('Inga bilder uppladdade ännu.')
                ));
                return;
            }

            visible.forEach(function (image) {
                var unused = !image.used_in.length && !here[image.id];
                var $item  = $('<div class="kb-lib-item">').attr('data-id', image.id);
                var $info  = $('<div class="kb-lib-info">');
                var usedText;

                if (here[image.id] && !image.used_in.length) {
                    usedText = t('Används i den här texten');
                } else if (image.used_in.length) {
                    usedText = t('Används i: ') + image.used_in.map(function (a) { return a.title; }).join(', ');
                } else {
                    usedText = t('Används inte');
                }

                $item.append($('<img alt="" loading="lazy">').attr('src', image.url));
                $info.append($('<span class="name">').text(image.original_name).attr('title', image.original_name));
                $info.append($('<span class="muted">').text(formatBytes(image.size_bytes) + ' · ' + image.created_at.slice(0, 10)));
                $info.append($('<div>').addClass(unused ? 'kb-lib-unused' : 'kb-lib-used').text(usedText).attr('title', usedText));
                $item.append($info);

                if (options.onSelect) {
                    $item.addClass('selectable').attr({ tabindex: 0, role: 'button', title: t('Infoga bilden') });
                }

                if (unused) {
                    $item.append(
                        $('<button type="button" class="kb-lib-delete" title="Ta bort bilden">&#128465;</button>')
                    );
                }

                $grid.append($item);
            });
        }

        function load() {
            $grid.html($('<p class="muted">').text(t('Hämtar bilder...')));

            api('kb_images', {}).done(function (res) {
                images = res.images || [];
                render();
            });
        }

        function remove(ids, question) {
            if (!ids.length) {
                return;
            }

            uiConfirm(question).done(function (ok) {
                if (!ok) {
                    return;
                }

                api('kb_image_delete', { ids: ids }).done(function () {
                    images = images.filter(function (image) {
                        return ids.indexOf(image.id) === -1;
                    });
                    render();
                });
            });
        }

        // Händelser kopplas en gång per bibliotek
        if (!$root.data('ready')) {
            $root.data('ready', true);

            $root.on('change', '.kb-library-filter', function () {
                filter = $(this).val();
                render();
            });

            $root.on('click', '.kb-library-upload', function () {
                $('#kb-image-input').trigger('click');
            });

            $root.on('click', '.kb-library-delete-unused', function () {
                var here = usedHere();
                var ids  = images.filter(function (image) {
                    return !image.used_in.length && !here[image.id];
                }).map(function (image) {
                    return image.id;
                });

                remove(ids, t('Ta bort {count} oanvända bilder? Det går inte att ångra.', { count: ids.length }));
            });

            $root.on('click', '.kb-lib-delete', function (e) {
                e.stopPropagation();
                remove([Number($(this).closest('.kb-lib-item').data('id'))], t('Ta bort bilden? Det går inte att ångra.'));
            });

            $root.on('click keydown', '.kb-lib-item.selectable', function (e) {
                if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') {
                    return;
                }

                e.preventDefault();

                var id = Number($(this).data('id'));
                var image = images.filter(function (item) { return item.id === id; })[0];

                if (image && $root.data('onSelect')) {
                    $root.data('onSelect')(image);
                }
            });
        }

        $root.data('onSelect', options.onSelect || null);
        load();
    }

    // Sidan Bilder (utan editor): uppladdning direkt till biblioteket
    var $libraryPage = $('.kb-library-page .kb-library');

    if ($libraryPage.length) {
        kbLibrary($libraryPage, {});

        $('#kb-image-input').on('change', function () {
            var files = this.files;
            var left  = files.length;

            $.each(files, function (_, file) {
                var data = new FormData();
                data.append('image', file);

                $.ajax({
                    url: baseUrl + '/api.php?action=kb_upload',
                    method: 'POST',
                    data: data,
                    processData: false,
                    contentType: false,
                    dataType: 'json'
                }).fail(function (xhr) {
                    uiAlert((xhr.responseJSON && xhr.responseJSON.error) || t('Bilden kunde inte laddas upp.'));
                }).always(function () {
                    left--;

                    if (left === 0) {
                        kbLibrary($libraryPage, {});
                    }
                });
            });

            this.value = '';
        });
    }

    if ($kbBody.length) {
        $('.kb-toolbar [data-wrap]').on('click', function () {
            var wrap = $(this).data('wrap');
            var line = !!$(this).data('line');

            kbInsert(wrap, line ? '' : wrap, line);
        });

        // "Bild" öppnar biblioteket: välj en befintlig bild eller ladda upp nya
        var kbDialog = document.getElementById('kb-library-dialog');

        $('#kb-image-button').on('click', function () {
            if (!kbDialog) {
                $('#kb-image-input').trigger('click');
                return;
            }

            kbDialog.showModal();
            kbLibrary($('#kb-library-dialog .kb-library'), {
                onSelect: function (image) {
                    kbDialog.close();
                    kbInsert('\n[bild:' + image.id + ']\n', '', false);
                }
            });
        });

        $('#kb-library-close').on('click', function () {
            kbDialog.close();
        });

        $('#kb-image-input').on('change', function () {
            if (kbDialog && kbDialog.open) {
                kbDialog.close();
            }

            kbUploadImages(this.files);
            this.value = '';
        });

        $kbBody.on('paste', function (e) {
            var items = (e.originalEvent.clipboardData || {}).items || [];
            var files = [];

            for (var i = 0; i < items.length; i++) {
                if (items[i].kind === 'file' && items[i].type.indexOf('image/') === 0) {
                    var blob = items[i].getAsFile();
                    files.push(new File([blob], 'skarmdump.' + (blob.type.split('/')[1] || 'png'), { type: blob.type }));
                }
            }

            if (files.length) {
                e.preventDefault();
                kbUploadImages(files);
            }
        });

        $kbBody.on('dragover', function (e) {
            e.preventDefault();
        });

        $kbBody.on('drop', function (e) {
            var files = e.originalEvent.dataTransfer.files;

            if (files.length) {
                e.preventDefault();
                kbUploadImages(files);
            }
        });

        $('.kb-tabs [data-tab]').on('click', function () {
            var preview = $(this).data('tab') === 'preview';

            $('.kb-tabs [data-tab]').removeClass('active');
            $(this).addClass('active');

            if (!preview) {
                $('#kb-preview').prop('hidden', true);
                $kbBody.prop('hidden', false).trigger('focus');
                return;
            }

            api('kb_preview', { body: $kbBody.val() }).done(function (res) {
                $('#kb-preview').html(res.html || $('<p class="muted">').text(t('Inget att visa.'))).prop('hidden', false);
                $kbBody.prop('hidden', true);
            });
        });
    }

    // ---------------------------------------------------------
    // Administration: grupper i Entra ID -> roller
    // ---------------------------------------------------------

    var $groupRows = $('#group-rows');

    if ($groupRows.length) {
        var groupIndex = $groupRows.children('tr').length;
        var guidRe     = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
        var $results   = $('.group-results');
        var $search    = $('#group-search');
        var searchTimer = null;

        function addGroupRow(id, name) {
            id = id.toLowerCase();

            var exists = $groupRows.find('input[name$="[group_id]"]').filter(function () {
                return this.value.toLowerCase() === id;
            }).length;

            if (exists) {
                uiAlert('Gruppen finns redan i listan.');
                return;
            }

            var $row = $($('#group-row-template').html());

            $row.find('[data-field]').each(function () {
                $(this).attr('name', 'map[' + groupIndex + '][' + $(this).data('field') + ']');
            });

            $row.find('[data-field="group_id"]').val(id);
            $row.find('[data-field="group_name"]').val(name || '');
            $groupRows.append($row);
            groupIndex++;

            $('#no-groups').prop('hidden', true);
            $search.val('');
            $results.prop('hidden', true).empty();
        }

        $(document).on('click', '.remove-group', function () {
            $(this).closest('tr').remove();
            $('#no-groups').prop('hidden', $groupRows.children('tr').length > 0);
        });

        $('#group-add-id').on('click', function () {
            var value = $search.val().trim();

            if (!guidRe.test(value)) {
                uiAlert('Klistra in gruppens Object ID (ett GUID), eller sök på namnet och välj i listan.');
                return;
            }

            addGroupRow(value, '');
        });

        $search.on('input', function () {
            var term = $search.val().trim();

            clearTimeout(searchTimer);

            if (term.length < 2 || guidRe.test(term)) {
                $results.prop('hidden', true).empty();
                return;
            }

            searchTimer = setTimeout(function () {
                $.ajax({
                    url: baseUrl + '/api.php?action=m365_groups',
                    method: 'POST',
                    data: { q: term },
                    dataType: 'json'
                }).done(function (res) {
                    $results.empty();

                    if (!res.groups.length) {
                        $results.append($('<li class="ac-empty">').text(t('Inga grupper hittades.')));
                    }

                    $.each(res.groups, function (_, group) {
                        $('<li></li>')
                            .html('<span class="ac-name">' + escapeHtml(group.name) + '</span>'
                                + '<span class="ac-email">' + escapeHtml(group.description || group.id) + '</span>')
                            .data('group', group)
                            .appendTo($results);
                    });

                    $results.prop('hidden', false);
                }).fail(function (xhr) {
                    $results.empty()
                        .append($('<li class="ac-empty"></li>').text((xhr.responseJSON && xhr.responseJSON.error) || t('Sökningen misslyckades.')))
                        .prop('hidden', false);
                });
            }, 250);
        });

        $results.on('mousedown', 'li', function (e) {
            e.preventDefault();
            var group = $(this).data('group');

            if (group) {
                addGroupRow(group.id, group.name);
            }
        });

        $search.on('blur', function () {
            setTimeout(function () {
                $results.prop('hidden', true);
            }, 150);
        });

        $search.on('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                $('#group-add-id').trigger('click');
            }
        });
    }

    // ---------------------------------------------------------
    // Kopieringsknappar och e-postinställningar
    // ---------------------------------------------------------

    $(document).on('click', '.copy-btn', function () {
        var $btn   = $(this);
        var $input = $($btn.data('copy'));
        var text   = $input.val();

        var done = function () {
            var label = $btn.text();
            $btn.text(t('Kopierat!'));
            setTimeout(function () {
                $btn.text(label);
            }, 1500);
        };

        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done);
        } else {
            $input.trigger('select');
            document.execCommand('copy');
            done();
        }
    });

    $('#driver').on('change', function () {
        var driver = $(this).val();

        $('.smtp-card').toggleClass('inactive', driver !== 'smtp');
        $('.driver-hint').prop('hidden', driver !== 'graph');
    }).trigger('change');

    // Mailhämtning: visa fälten för vald metod och föreslå standardport
    var fetchPorts = { imap: { ssl: 993, tls: 143, '': 143 }, pop3: { ssl: 995, tls: 110, '': 110 } };

    function suggestFetchPort(previousMethod, previousEnc) {
        var method = $('#fetch_method').val();
        var enc    = $('#fetch_encryption').val();
        var $port  = $('#fetch_port');
        var old    = fetchPorts[previousMethod] ? fetchPorts[previousMethod][previousEnc] : null;

        // Byt bara om porten fortfarande är en standardport
        if (fetchPorts[method] && (String($port.val()) === String(old) || $port.val() === '')) {
            $port.val(fetchPorts[method][enc]);
        }
    }

    function showFetchMethod() {
        var method = $('#fetch_method').val();

        $('.fetch-method').each(function () {
            var methods = String($(this).data('method')).split(' ');

            $(this).prop('hidden', methods.indexOf(method) === -1);
        });
    }

    var lastFetchMethod = $('#fetch_method').val();
    var lastFetchEnc    = $('#fetch_encryption').val();

    $('#fetch_method, #fetch_encryption').on('change', function () {
        suggestFetchPort(lastFetchMethod, lastFetchEnc);
        lastFetchMethod = $('#fetch_method').val();
        lastFetchEnc    = $('#fetch_encryption').val();
        showFetchMethod();
    });

    showFetchMethod();

    // ---------------------------------------------------------
    // Passkeys (WebAuthn)
    // ---------------------------------------------------------

    function b64urlToBuffer(value) {
        var base64 = value.replace(/-/g, '+').replace(/_/g, '/');
        var binary = atob(base64 + '==='.slice((base64.length + 3) % 4));
        var bytes  = new Uint8Array(binary.length);

        for (var i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }

        return bytes.buffer;
    }

    function bufferToB64url(buffer) {
        var bytes  = new Uint8Array(buffer);
        var binary = '';

        for (var i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }

        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function passkeyPost(action, payload) {
        return $.ajax({
            url: baseUrl + '/passkey.php?action=' + action,
            method: 'POST',
            data: JSON.stringify(payload || {}),
            contentType: 'application/json',
            dataType: 'json'
        });
    }

    function passkeyError(xhr) {
        uiAlert((xhr && xhr.responseJSON && xhr.responseJSON.error) || t('Passkey-åtgärden misslyckades.'));
    }

    var passkeysSupported = !!(window.PublicKeyCredential && navigator.credentials);

    // Logga in med passkey
    $('#passkey-login').on('click', function () {
        if (!passkeysSupported) {
            uiAlert('Din webbläsare stöder inte passkeys.');
            return;
        }

        passkeyPost('login_options').done(function (res) {
            var options = res.options;
            options.challenge = b64urlToBuffer(options.challenge);

            navigator.credentials.get({ publicKey: options }).then(function (cred) {
                passkeyPost('login', {
                    id: cred.id,
                    clientDataJSON: bufferToB64url(cred.response.clientDataJSON),
                    authenticatorData: bufferToB64url(cred.response.authenticatorData),
                    signature: bufferToB64url(cred.response.signature)
                }).done(function (result) {
                    window.location = result.redirect;
                }).fail(passkeyError);
            }).catch(function () {
                // Användaren avbröt
            });
        }).fail(passkeyError);
    });

    // Registrera ny passkey på profilsidan
    $('#passkey-register').on('click', function () {
        if (!passkeysSupported) {
            uiAlert('Din webbläsare stöder inte passkeys.');
            return;
        }

        var name = $('#passkey-name').val().trim() || t('Passkey');

        passkeyPost('register_options').done(function (res) {
            var options = res.options;

            options.challenge = b64urlToBuffer(options.challenge);
            options.user.id   = b64urlToBuffer(options.user.id);
            options.excludeCredentials = options.excludeCredentials.map(function (c) {
                return { type: c.type, id: b64urlToBuffer(c.id) };
            });

            navigator.credentials.create({ publicKey: options }).then(function (cred) {
                var response = cred.response;

                if (typeof response.getPublicKey !== 'function' || !response.getPublicKey()) {
                    uiAlert('Webbläsaren är för gammal för passkeys. Uppdatera och försök igen.');
                    return;
                }

                passkeyPost('register', {
                    name: name,
                    id: cred.id,
                    clientDataJSON: bufferToB64url(response.clientDataJSON),
                    authenticatorData: bufferToB64url(response.getAuthenticatorData()),
                    publicKey: bufferToB64url(response.getPublicKey()),
                    publicKeyAlgorithm: response.getPublicKeyAlgorithm()
                }).done(function () {
                    window.location.reload();
                }).fail(passkeyError);
            }).catch(function () {
                // Användaren avbröt
            });
        }).fail(passkeyError);
    });

    // ------------------------------------------------------------------
    // Sortering av tabeller genom klick på rubriken.
    // Ärendelistan sorteras på servern (sort_header i layout.php),
    // övriga tabeller sorteras här i webbläsaren.
    // ------------------------------------------------------------------

    function sortValue(cell) {
        var raw = cell.getAttribute('data-sort');

        if (raw === null) {
            raw = cell.textContent.replace(/\s+/g, ' ').trim();
        }

        // Tal med svensk decimal, t.ex. "1 234,5" eller "21 %"
        var numeric = raw.replace(/[\s\u00a0%]/g, '').replace(',', '.');

        if (numeric !== '' && /^-?\d+(\.\d+)?$/.test(numeric)) {
            return { number: parseFloat(numeric), text: raw };
        }

        return { number: null, text: raw };
    }

    function compareValues(a, b) {
        var emptyA = a.text === '' || a.text === '-' || a.text === '–';
        var emptyB = b.text === '' || b.text === '-' || b.text === '–';

        // Tomma värden hamnar alltid sist
        if (emptyA !== emptyB) {
            return emptyA ? 1 : -1;
        }

        if (a.number !== null && b.number !== null) {
            return a.number - b.number;
        }

        return a.text.localeCompare(b.text, 'sv', { numeric: true, sensitivity: 'base' });
    }

    $('table.table').not('.tickets-table, .no-sort').each(function () {
        var table = this;
        var tbody = table.tBodies[0];

        if (!table.tHead || !tbody || tbody.rows.length < 2 || $(tbody).find('td[colspan]').length) {
            return;
        }

        $(table.tHead.rows[0].cells).each(function (index, th) {
            if ($(th).hasClass('no-sort') || $(th).text().trim() === '') {
                return;
            }

            $(th).addClass('sortable client-sort').attr({ tabindex: 0, 'aria-sort': 'none' });
            $(th).append('<span class="sort-arrow"></span>');
        });

        $(table.tHead).on('click keydown', 'th.client-sort', function (e) {
            if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') {
                return;
            }

            e.preventDefault();

            var th        = this;
            var index     = th.cellIndex;
            var ascending = th.getAttribute('aria-sort') !== 'ascending';
            var rows      = Array.prototype.slice.call(tbody.rows);

            rows.sort(function (rowA, rowB) {
                var result = compareValues(sortValue(rowA.cells[index]), sortValue(rowB.cells[index]));

                return ascending ? result : -result;
            });

            rows.forEach(function (row) {
                tbody.appendChild(row);
            });

            $(table.tHead).find('th.client-sort').removeClass('sorted').attr('aria-sort', 'none').find('.sort-arrow').text('');
            $(th).addClass('sorted').attr('aria-sort', ascending ? 'ascending' : 'descending');
            $(th).find('.sort-arrow').text(ascending ? ' ▲' : ' ▼');
        });
    });

    // ------------------------------------------------------------------
    // Flera kategorier på ett ärende (ärendesidan, operatörer)
    // ------------------------------------------------------------------

    $('.category-picker').each(function () {
        var $picker = $(this);
        var $chips  = $picker.find('.category-chips');
        var saving  = null;

        function renderChips(categories) {
            $chips.empty();

            if (!categories.length) {
                $chips.append($('<span class="muted small">').text($picker.data('empty')));
                return;
            }

            categories.forEach(function (category) {
                $chips.append($('<span class="tag">').text(category.name));
            });
        }

        $picker.on('change', 'input[type=checkbox]', function () {
            var ids = $picker.find('input[type=checkbox]:checked').map(function () {
                return this.value;
            }).get();

            // Vänta in föregående sparning så att ordningen blir rätt
            var send = function () {
                return api('set_categories', { ticket_id: $picker.data('ticket'), ids: ids }).done(function (res) {
                    renderChips(res.categories || []);
                });
            };

            saving = saving ? saving.then(send, send) : send();
        });

        // Stäng menyn vid klick utanför
        $(document).on('click', function (e) {
            if (!$(e.target).closest($picker).length) {
                $picker.find('details.category-menu').prop('open', false);
            }
        });
    });

    // ------------------------------------------------------------------
    // Kolumner i ärendelistan: dra eller använd pilarna för att ändra
    // ordning, kryssa för att visa. Sparas på användarens konto.
    // ------------------------------------------------------------------

    var $ticketTable = $('.tickets-table');
    var $columnMenu  = $('.column-menu');
    var $columnList  = $columnMenu.find('.column-order');

    if ($columnList.length) {
        var saveTimer = null;

        var columnState = function () {
            var order  = [];
            var hidden = [];

            $columnList.children('li').each(function () {
                var key = $(this).data('col');

                order.push(key);

                if (!$(this).find('input[type=checkbox]').is(':checked')) {
                    hidden.push(key);
                }
            });

            return { order: order, hidden: hidden };
        };

        // Flytta cellerna i tabellen och visa/dölj enligt menyn
        var applyColumnState = function (state) {
            $ticketTable.find('tr').each(function () {
                var row = this;

                state.order.forEach(function (key) {
                    var cell = row.querySelector('[data-col="' + key + '"]');

                    if (cell) {
                        row.appendChild(cell);
                    }
                });
            });

            $ticketTable.find('[data-col]').each(function () {
                $(this).toggleClass('col-hidden', state.hidden.indexOf($(this).data('col')) !== -1);
            });
        };

        var columnsChanged = function () {
            var state = columnState();

            applyColumnState(state);

            // Vänta lite så att flera snabba ändringar blir en sparning
            clearTimeout(saveTimer);
            saveTimer = setTimeout(function () {
                api('save_columns', { order: state.order, hidden: state.hidden });
            }, 400);
        };

        $columnList.on('change', 'input[type=checkbox]', columnsChanged);

        $columnList.on('click', '.move-up, .move-down', function (e) {
            e.preventDefault();

            var $item = $(this).closest('li');

            if ($(this).hasClass('move-up')) {
                $item.prev().before($item);
            } else {
                $item.next().after($item);
            }

            columnsChanged();
        });

        // Dra och släpp i listan
        var dragged = null;

        $columnList.on('dragstart', 'li', function (e) {
            dragged = this;
            $(this).addClass('dragging');
            e.originalEvent.dataTransfer.effectAllowed = 'move';
            e.originalEvent.dataTransfer.setData('text/plain', $(this).data('col'));
        });

        $columnList.on('dragover', 'li', function (e) {
            if (!dragged || dragged === this) {
                return;
            }

            e.preventDefault();

            var rect  = this.getBoundingClientRect();
            var after = e.originalEvent.clientY > rect.top + rect.height / 2;

            if (after) {
                $(this).after(dragged);
            } else {
                $(this).before(dragged);
            }
        });

        $columnList.on('dragend', 'li', function () {
            $(this).removeClass('dragging');
            dragged = null;
            columnsChanged();
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest($columnMenu).length) {
                $columnMenu.prop('open', false);
            }
        });
    }

    // ------------------------------------------------------------------
    // @-taggning (nytt ärende och kommentarer).
    // Fungerar både i vanliga textfält och i redigeraren för formaterad text.
    // Skriv @ och början av ett namn, välj med pil/Enter/Tab eller klick.
    // Valda personer läggs i dolda fält mentions[] i formuläret.
    // ------------------------------------------------------------------

    /**
     * Markörens position i ett textfält, i pixlar från fältets övre vänstra hörn.
     * Bygger en osynlig kopia av fältet med samma typsnitt och bredd och mäter
     * var en markering hamnar efter texten fram till markören.
     */
    function caretCoordinates(textarea, position) {
        var style  = window.getComputedStyle(textarea);
        var mirror = document.createElement('div');
        var marker = document.createElement('span');
        var props  = [
            'boxSizing', 'width', 'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth',
            'paddingTop', 'paddingRight', 'paddingBottom', 'paddingLeft', 'fontStyle', 'fontVariant', 'fontWeight',
            'fontStretch', 'fontSize', 'lineHeight', 'fontFamily', 'textAlign', 'textTransform', 'textIndent',
            'letterSpacing', 'wordSpacing', 'tabSize'
        ];

        props.forEach(function (prop) {
            mirror.style[prop] = style[prop];
        });

        mirror.style.position   = 'absolute';
        mirror.style.visibility = 'hidden';
        mirror.style.top        = '0';
        mirror.style.left       = '-9999px';
        mirror.style.whiteSpace = 'pre-wrap';
        mirror.style.wordWrap   = 'break-word';
        mirror.style.overflow   = 'hidden';

        mirror.textContent = textarea.value.slice(0, position);
        marker.textContent = textarea.value.slice(position) || '.';
        mirror.appendChild(marker);
        document.body.appendChild(mirror);

        var lineHeight = parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.4;
        var result     = {
            top: marker.offsetTop - textarea.scrollTop,
            left: marker.offsetLeft - textarea.scrollLeft,
            height: lineHeight
        };

        document.body.removeChild(mirror);

        return result;
    }

    var MENTION_PATTERN = /(^|[\s( ])@([^\s@ ]{0,30}(?: [^\s@ ]{0,30})?)$/;

    /**
     * Gemensam förslagslista. adapter beskriver fältet:
     *   element    elementet som tar emot tangenter
     *   form       formuläret som mentions[] läggs i
     *   query()    texten efter @ fram till markören, eller null
     *   replace(s) ersätt @texten med s
     *   caret()    markörens rad i fönstret: {left, top, bottom}
     */
    function attachMentions(adapter) {
        var $list   = $('<ul class="mention-list" role="listbox" hidden></ul>').appendTo(document.body);
        var users   = [];
        var active  = 0;
        var request = null;
        var timer   = null;

        function close() {
            $list.prop('hidden', true).empty();
            users = [];
        }

        function place() {
            var caret  = adapter.caret();
            var height = $list.outerHeight();
            var width  = $list.outerWidth();
            var top    = caret.bottom + 4;

            if (top + height > window.innerHeight - 8 && caret.top - height - 4 > 0) {
                top = caret.top - height - 4;
            }

            $list.css({
                top: top,
                left: Math.max(8, Math.min(caret.left, window.innerWidth - width - 8))
            });
        }

        function render() {
            $list.empty();

            if (!users.length) {
                close();
                return;
            }

            users.forEach(function (user, index) {
                var $item = $('<li class="mention-item" role="option">')
                    .toggleClass('active', index === active)
                    .attr('data-index', index);

                $item.append($('<strong>').text(user.name));

                if (user.operator) {
                    $item.append(' ', $('<span class="role-tag">').text(t('Support')));
                }

                $item.append($('<span class="muted small">').text(user.email));
                $list.append($item);
            });

            $list.prop('hidden', false);
            place();
        }

        function search() {
            var q = adapter.query();

            if (q === null) {
                close();
                return;
            }

            if (request) {
                request.abort();
            }

            var internal = adapter.form.find('input[name=internal]').is(':checked') ? 1 : 0;

            request = $.getJSON(baseUrl + '/api.php', { action: 'mention_users', q: q, internal: internal })
                .done(function (res) {
                    users  = res.users || [];
                    active = 0;
                    render();
                });
        }

        function choose(user) {
            adapter.replace('@' + user.name + ' ');

            if (!adapter.form.find('input[name="mentions[]"][value="' + user.id + '"]').length) {
                adapter.form.append($('<input type="hidden" name="mentions[]">').val(user.id));
            }

            close();
            adapter.element.focus();
        }

        $(adapter.element).on('input click keyup', function (e) {
            if (e.type === 'keyup' && ['ArrowDown', 'ArrowUp', 'Enter', 'Tab', 'Escape'].indexOf(e.key) !== -1) {
                return;
            }

            clearTimeout(timer);
            timer = setTimeout(search, 150);
        });

        $(adapter.element).on('keydown', function (e) {
            if ($list.prop('hidden') || !users.length) {
                return;
            }

            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                active = (active + (e.key === 'ArrowDown' ? 1 : -1) + users.length) % users.length;
                render();
            } else if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                e.stopImmediatePropagation();
                choose(users[active]);
            } else if (e.key === 'Escape') {
                e.preventDefault();
                close();
            }
        });

        // mousedown i stället för click så att fältet inte hinner tappa fokus
        $list.on('mousedown', '.mention-item', function (e) {
            e.preventDefault();
            choose(users[Number($(this).data('index'))]);
        });

        $(adapter.element).on('blur', function () {
            setTimeout(close, 150);
        });

        $(window).on('scroll resize', function () {
            if (!$list.prop('hidden')) {
                place();
            }
        });
    }

    // Vanliga textfält
    $('textarea.mention-input').not('.rich-input').each(function () {
        var textarea = this;

        attachMentions({
            element: textarea,
            form: $(textarea).closest('form'),
            query: function () {
                var match = textarea.value.slice(0, textarea.selectionStart).match(MENTION_PATTERN);

                return match ? match[2] : null;
            },
            replace: function (insert) {
                var caret  = textarea.selectionStart;
                var before = textarea.value.slice(0, caret);
                var start  = before.lastIndexOf('@');

                textarea.value = before.slice(0, start) + insert + textarea.value.slice(caret);
                textarea.selectionStart = textarea.selectionEnd = start + insert.length;
            },
            caret: function () {
                var rect  = textarea.getBoundingClientRect();
                var caret = caretCoordinates(textarea, textarea.selectionStart);

                return {
                    left: rect.left + caret.left,
                    top: rect.top + caret.top,
                    bottom: rect.top + caret.top + caret.height
                };
            }
        });
    });

    // ------------------------------------------------------------------
    // Redigerare för formaterad text (nytt ärende och kommentarer).
    //
    // Ett textfält med klassen rich-input byts mot en redigerare med
    // verktygsrad. Textfältet finns kvar (dolt) med ren text, och HTML:en
    // skickas i fältet body_html. Servern rensar all HTML mot en vitlista.
    // Bilder som klistras in laddas upp direkt och hamnar där markören står.
    // ------------------------------------------------------------------

    var RTE_TAGS = {
        P: 'p', BR: 'br', SPAN: 'span', STRONG: 'strong', B: 'strong', EM: 'em', I: 'em', U: 'u',
        S: 's', STRIKE: 's', DEL: 's', H1: 'h2', H2: 'h2', H3: 'h3', H4: 'h4', UL: 'ul', OL: 'ol',
        LI: 'li', BLOCKQUOTE: 'blockquote', PRE: 'pre', CODE: 'code', HR: 'hr', A: 'a', IMG: 'img',
        TABLE: 'table', THEAD: 'thead', TBODY: 'tbody', TR: 'tr', TH: 'th', TD: 'td', DIV: 'p', FONT: 'span'
    };

    var RTE_DROP = ['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'META', 'LINK', 'TITLE', 'HEAD', 'SVG', 'NOSCRIPT', 'TEMPLATE'];

    // Färgnamnen översätts via t(color[1]). För ordlistan:
    // t('Röd') t('Orange') t('Gul') t('Grön') t('Blå') t('Lila') t('Grå') t('Rosa')
    var RTE_COLORS = [
        ['#dc2626', 'Röd'], ['#ea580c', 'Orange'], ['#ca8a04', 'Gul'], ['#16a34a', 'Grön'],
        ['#2563eb', 'Blå'], ['#9333ea', 'Lila'], ['#6b7280', 'Grå']
    ];

    var RTE_HIGHLIGHTS = [
        ['#fef08a', 'Gul'], ['#bbf7d0', 'Grön'], ['#bfdbfe', 'Blå'], ['#fbcfe8', 'Rosa'], ['#fed7aa', 'Orange']
    ];

    /**
     * Rensa inklistrad HTML (t.ex. från Word eller en webbsida) innan den
     * hamnar i redigeraren. Servern rensar igen när texten sparas.
     */
    function rteClean(html) {
        var doc  = new DOMParser().parseFromString('<body>' + html + '</body>', 'text/html');
        var out  = document.createElement('div');

        function copy(node, parent) {
            if (node.nodeType === 3) {
                parent.appendChild(document.createTextNode(node.nodeValue));
                return;
            }

            if (node.nodeType !== 1 || RTE_DROP.indexOf(node.tagName) !== -1) {
                return;
            }

            var tag = RTE_TAGS[node.tagName];

            // Okända taggar: behåll innehållet. Bilder från andra sidor tas inte med.
            if (!tag || (tag === 'img' && !node.getAttribute('data-attachment'))) {
                Array.prototype.forEach.call(node.childNodes, function (child) {
                    copy(child, parent);
                });
                return;
            }

            var element = document.createElement(tag);
            var color   = node.style ? node.style.color : '';
            var bg      = node.style ? node.style.backgroundColor : '';

            if (node.tagName === 'FONT' && node.getAttribute('color')) {
                color = node.getAttribute('color');
            }

            if (tag === 'span' || tag === 'p' || tag === 'td' || tag === 'th') {
                if (color) {
                    element.style.color = color;
                }

                if (bg && bg !== 'transparent') {
                    element.style.backgroundColor = bg;
                }
            }

            if (tag === 'a' && /^(https?:|mailto:)/i.test(node.getAttribute('href') || '')) {
                element.setAttribute('href', node.getAttribute('href'));
            }

            if (tag === 'img') {
                element.setAttribute('data-attachment', node.getAttribute('data-attachment'));
                element.setAttribute('src', node.getAttribute('src'));
            }

            // Fetstil, kursiv o.s.v. som stil (t.ex. från Google Docs) blir riktiga taggar
            var inner = element;
            var style = node.style || {};

            [
                ['strong', /^(bold|bolder|[6-9]00)$/.test(style.fontWeight || '') && tag !== 'strong'],
                ['em', /italic|oblique/.test(style.fontStyle || '') && tag !== 'em'],
                ['u', /underline/.test(style.textDecoration || style.textDecorationLine || '') && tag !== 'u'],
                ['s', /line-through/.test(style.textDecoration || style.textDecorationLine || '') && tag !== 's']
            ].forEach(function (format) {
                if (format[1]) {
                    var wrapper = document.createElement(format[0]);
                    inner.appendChild(wrapper);
                    inner = wrapper;
                }
            });

            Array.prototype.forEach.call(node.childNodes, function (child) {
                copy(child, inner);
            });

            parent.appendChild(element);
        }

        Array.prototype.forEach.call(doc.body.childNodes, function (child) {
            copy(child, out);
        });

        return out.innerHTML;
    }

    function rteEscape(text) {
        return $('<div>').text(text).html();
    }

    // Kan även anropas för textfält som skapas senare: initRichEditor.call(textarea)
    function initRichEditor() {
        var textarea = this;
        var $form    = $(textarea).closest('form');
        var $html    = $('<input type="hidden" name="body_html">');
        var $editor  = $('<div class="rte"></div>');
        var $bar     = $('<div class="rte-toolbar" role="toolbar"></div>');
        var $content = $('<div class="rte-content" contenteditable="true" role="textbox" aria-multiline="true"></div>');
        var content  = $content.get(0);
        var saved    = null;

        $content.attr('data-placeholder', textarea.getAttribute('placeholder') || '');
        $content.css('min-height', Math.max(120, (parseInt(textarea.getAttribute('rows'), 10) || 5) * 24) + 'px');

        // Startinnehåll: sparad HTML (t.ex. efter ett valideringsfel) eller texten i fältet
        var initial = textarea.getAttribute('data-html');

        if (initial) {
            content.innerHTML = rteClean(initial);
        } else if (textarea.value) {
            content.innerHTML = textarea.value.split('\n').map(function (line) {
                return '<p>' + (rteEscape(line) || '<br>') + '</p>';
            }).join('');
        }

        // Verktygsraden
        function button(command, label, title, value) {
            return $('<button type="button" class="rte-btn">')
                .attr({ 'data-command': command, 'data-value': value || '', title: title, 'aria-label': title })
                .html(label);
        }

        function colorMenu(command, label, title, colors) {
            var $wrap = $('<span class="rte-menu">');
            var $pop  = $('<span class="rte-pop" hidden>');

            colors.forEach(function (color) {
                $pop.append($('<button type="button" class="rte-swatch">')
                    .attr({ 'data-command': command, 'data-value': color[0], title: t(color[1]) })
                    .css('background', color[0]));
            });

            $pop.append($('<button type="button" class="rte-swatch rte-swatch-none">')
                .attr({ 'data-command': command, 'data-value': '', title: t('Ingen färg') })
                .text('×'));

            $wrap.append($('<button type="button" class="rte-btn rte-toggle">').attr({ title: title, 'aria-label': title }).html(label), $pop);

            return $wrap;
        }

        $bar.append(
            button('bold', '<strong>B</strong>', t('Fetstil (Ctrl+B)')),
            button('italic', '<em>I</em>', t('Kursiv (Ctrl+I)')),
            button('underline', '<u>U</u>', t('Understruken (Ctrl+U)')),
            button('strikeThrough', '<s>S</s>', t('Genomstruken')),
            $('<span class="rte-sep">'),
            colorMenu('foreColor', '<span class="rte-color-a">A</span>', t('Textfärg'), RTE_COLORS),
            colorMenu('hiliteColor', '<span class="rte-hilite">A</span>', t('Överstrykning'), RTE_HIGHLIGHTS),
            $('<span class="rte-sep">'),
            button('formatBlock', 'H', t('Rubrik'), 'h3'),
            button('insertUnorderedList', '&bull;&#8801;', t('Punktlista')),
            button('insertOrderedList', '1.&#8801;', t('Numrerad lista')),
            button('table', '&#9638;', t('Infoga tabell')),
            button('link', '&#128279;', t('Länk')),
            button('image', '&#128247;', t('Infoga bild')),
            $('<span class="rte-sep">'),
            button('removeFormat', '&#10005;<small>A</small>', t('Rensa formatering'))
        );

        // Knappar för tabellen, syns när markören står i en tabell
        var $tableBar = $('<span class="rte-table-tools" hidden></span>').append(
            button('rowAdd', t('+ rad'), t('Lägg till rad')),
            button('colAdd', t('+ kolumn'), t('Lägg till kolumn')),
            button('rowDel', t('− rad'), t('Ta bort rad')),
            button('colDel', t('− kolumn'), t('Ta bort kolumn'))
        );

        $bar.append($tableBar);

        var $fileInput = $('<input type="file" accept="image/png,image/jpeg,image/gif,image/webp" multiple hidden>');

        $editor.append($bar, $content, $fileInput);
        $(textarea).before($editor).hide().prop('required', false).removeClass('paste-target');
        $(textarea).after($html);

        // Synka dolda fält: ren text och HTML
        function sync() {
            textarea.value = content.innerText.replace(/ /g, ' ').replace(/\u200b/g, '').trim();
            $html.val(content.innerHTML);
            $editor.toggleClass('is-empty', textarea.value === '' && !content.querySelector('img'));
        }

        function saveSelection() {
            var selection = window.getSelection();

            if (selection.rangeCount && content.contains(selection.anchorNode)) {
                saved = selection.getRangeAt(0).cloneRange();
            }
        }

        function restoreSelection() {
            content.focus();

            if (saved) {
                var selection = window.getSelection();
                selection.removeAllRanges();
                selection.addRange(saved);
            }
        }

        function currentCell() {
            var selection = window.getSelection();
            var node      = selection.rangeCount ? selection.anchorNode : null;

            while (node && node !== content) {
                if (node.nodeType === 1 && (node.tagName === 'TD' || node.tagName === 'TH')) {
                    return node;
                }

                node = node.parentNode;
            }

            return null;
        }

        function updateToolbar() {
            $bar.find('[data-command="bold"], [data-command="italic"], [data-command="underline"], [data-command="strikeThrough"], [data-command="insertUnorderedList"], [data-command="insertOrderedList"]').each(function () {
                var state = false;

                try {
                    state = document.queryCommandState($(this).data('command'));
                } catch (e) {
                    state = false;
                }

                $(this).toggleClass('active', state);
            });

            $tableBar.prop('hidden', !currentCell());
        }

        function exec(command, value) {
            restoreSelection();

            // Färger kräver CSS-läget. Allt annat ska bli vanliga taggar (<strong>, <em> ...),
            // annars skriver Chrome fetstil som <span style="font-weight: bold">.
            var cssMode = command === 'foreColor' || command === 'hiliteColor';

            try {
                document.execCommand('styleWithCSS', false, cssMode);
            } catch (e) {
                // Äldre webbläsare
            }

            document.execCommand(command, false, value);

            if (cssMode) {
                try {
                    document.execCommand('styleWithCSS', false, false);
                } catch (e) {
                    // Äldre webbläsare
                }
            }
            saveSelection();
            sync();
            updateToolbar();
        }

        // Infoga HTML där markören står. Görs direkt i dokumentet i stället för med
        // execCommand('insertHTML'), som lägger till temats textfärg på allt som infogas.
        /**
         * Ta bort text- eller bakgrundsfärg.
         * Utan markering: flytta markören ut ur den färgade texten, så att det
         * man skriver härnäst blir ofärgat. Med markering: färga med en
         * markörfärg och plocka sedan bort den, så att bara det markerade ändras.
         */
        var CLEAR_MARK = 'rgb(1, 2, 3)';

        function coloredAncestor(node, property) {
            while (node && node !== content) {
                if (node.nodeType === 1) {
                    if (property === 'color' && node.tagName === 'FONT' && node.getAttribute('color')) {
                        return node;
                    }

                    if (node.style && node.style[property] && node.style[property] !== 'transparent') {
                        return node;
                    }
                }

                node = node.parentNode;
            }

            return null;
        }

        function unwrapElement(el) {
            while (el.firstChild) {
                el.parentNode.insertBefore(el.firstChild, el);
            }

            el.parentNode.removeChild(el);
        }

        function clearColor(property) {
            restoreSelection();

            var selection = window.getSelection();

            if (!selection.rangeCount) {
                return;
            }

            if (selection.isCollapsed) {
                var colored = coloredAncestor(selection.anchorNode, property);

                if (colored) {
                    // Ett osynligt tecken efter den färgade texten att skriva vidare från
                    var spacer = document.createTextNode('\u200b');
                    colored.parentNode.insertBefore(spacer, colored.nextSibling);

                    var range = document.createRange();
                    range.setStart(spacer, 1);
                    range.collapse(true);
                    selection.removeAllRanges();
                    selection.addRange(range);
                    saveSelection();
                }

                sync();
                return;
            }

            exec(property === 'color' ? 'foreColor' : 'hiliteColor', CLEAR_MARK);

            Array.prototype.forEach.call(content.querySelectorAll('font[color], [style]'), function (el) {
                if (el.tagName === 'FONT' && /^#?0?10203$|rgb\(1, 2, 3\)/i.test(el.getAttribute('color') || '')) {
                    unwrapElement(el);
                    return;
                }

                if (el.style && el.style[property] === CLEAR_MARK) {
                    el.style[property] = '';

                    if (!el.getAttribute('style') && el.tagName === 'SPAN') {
                        unwrapElement(el);
                    }
                }
            });

            sync();
        }

        function insertHtml(html) {
            restoreSelection();

            var selection = window.getSelection();

            if (!selection.rangeCount || !content.contains(selection.anchorNode)) {
                content.insertAdjacentHTML('beforeend', html);
                sync();
                return;
            }

            var range    = selection.getRangeAt(0);
            var template = document.createElement('template');

            template.innerHTML = html;

            var fragment = template.content;
            var last     = fragment.lastChild;

            range.deleteContents();
            range.insertNode(fragment);

            if (last) {
                var after = document.createRange();
                after.setStartAfter(last);
                after.collapse(true);
                selection.removeAllRanges();
                selection.addRange(after);
            }

            saveSelection();
            sync();
        }

        function insertTable() {
            var rows = '';

            for (var r = 0; r < 3; r++) {
                var cells = '';

                for (var c = 0; c < 3; c++) {
                    var first = r === 0 && c === 0 ? ' id="rte-first-cell"' : '';
                    cells += r === 0 ? '<th' + first + '><br></th>' : '<td><br></td>';
                }

                rows += '<tr>' + cells + '</tr>';
            }

            insertHtml('<table><tbody>' + rows + '</tbody></table><p><br></p>');

            // Ställ markören i första cellen
            var firstCell = document.getElementById('rte-first-cell');

            if (firstCell) {
                firstCell.removeAttribute('id');

                var range = document.createRange();
                range.selectNodeContents(firstCell);
                range.collapse(true);
                window.getSelection().removeAllRanges();
                window.getSelection().addRange(range);
                saveSelection();
                updateToolbar();
            }
        }

        function tableAction(action) {
            var cell = currentCell();

            if (!cell) {
                return;
            }

            var row   = cell.parentNode;
            var table = row.closest('table');
            var index = Array.prototype.indexOf.call(row.children, cell);

            if (action === 'rowAdd') {
                var newRow = row.cloneNode(true);

                Array.prototype.forEach.call(newRow.children, function (c) {
                    var td = document.createElement('td');
                    td.innerHTML = '<br>';
                    newRow.replaceChild(td, c);
                });

                row.parentNode.insertBefore(newRow, row.nextSibling);
            } else if (action === 'colAdd') {
                Array.prototype.forEach.call(table.querySelectorAll('tr'), function (tr) {
                    var ref  = tr.children[index];
                    var cell2 = document.createElement(ref && ref.tagName === 'TH' ? 'th' : 'td');
                    cell2.innerHTML = '<br>';
                    tr.insertBefore(cell2, ref ? ref.nextSibling : null);
                });
            } else if (action === 'rowDel') {
                if (table.querySelectorAll('tr').length > 1) {
                    row.parentNode.removeChild(row);
                } else {
                    table.parentNode.removeChild(table);
                }
            } else if (action === 'colDel') {
                if (row.children.length > 1) {
                    Array.prototype.forEach.call(table.querySelectorAll('tr'), function (tr) {
                        if (tr.children[index]) {
                            tr.removeChild(tr.children[index]);
                        }
                    });
                } else {
                    table.parentNode.removeChild(table);
                }
            }

            sync();
            updateToolbar();
        }

        // Ladda upp bilder och lägg dem där markören står
        function uploadImages(files) {
            Array.prototype.forEach.call(files, function (file) {
                if (!/^image\//.test(file.type)) {
                    return;
                }

                var marker = 'rte-upload-' + Date.now() + '-' + Math.random().toString(36).slice(2);

                insertHtml('<img class="rte-uploading" id="' + marker + '" alt="">');

                var data = new FormData();
                data.append('image', file, file.name || 'bild.png');

                $.ajax({
                    url: baseUrl + '/api.php?action=upload_inline',
                    method: 'POST',
                    data: data,
                    processData: false,
                    contentType: false,
                    dataType: 'json'
                }).done(function (res) {
                    var img = document.getElementById(marker);

                    if (img) {
                        img.removeAttribute('id');
                        img.removeAttribute('class');
                        img.setAttribute('data-attachment', res.id);
                        img.setAttribute('src', res.url);
                    }

                    sync();
                }).fail(function (xhr) {
                    var img = document.getElementById(marker);

                    if (img) {
                        img.parentNode.removeChild(img);
                    }

                    uiAlert((xhr.responseJSON && xhr.responseJSON.error) || t('Bilden kunde inte laddas upp.'));
                    sync();
                });
            });
        }

        // Verktygsraden: mousedown så att markeringen i texten inte försvinner
        $bar.on('mousedown', 'button', function (e) {
            e.preventDefault();
        });

        $bar.on('click', '.rte-toggle', function () {
            var $pop = $(this).siblings('.rte-pop');

            $bar.find('.rte-pop').not($pop).prop('hidden', true);
            $pop.prop('hidden', !$pop.prop('hidden'));
        });

        $bar.on('click', '[data-command]', function () {
            var command = $(this).data('command');
            var value   = String($(this).attr('data-value') || '');

            $bar.find('.rte-pop').prop('hidden', true);

            if (command === 'table') {
                insertTable();
            } else if (command === 'image') {
                $fileInput.trigger('click');
            } else if (command === 'link') {
                var url = window.prompt(t('Adress (https://...)'), 'https://');

                if (url && /^(https?:\/\/|mailto:)/i.test(url)) {
                    exec('createLink', url);
                }
            } else if (/^(rowAdd|colAdd|rowDel|colDel)$/.test(command)) {
                tableAction(command);
            } else if (command === 'formatBlock') {
                var isHeading = document.queryCommandValue('formatBlock').toLowerCase() === value;
                exec('formatBlock', isHeading ? 'p' : value);
            } else if ((command === 'foreColor' || command === 'hiliteColor') && value === '') {
                clearColor(command === 'foreColor' ? 'color' : 'backgroundColor');
            } else {
                exec(command, value || null);
            }
        });

        $fileInput.on('change', function () {
            uploadImages(this.files);
            this.value = '';
        });

        $content.on('input', function () {
            saveSelection();
            sync();
        });

        $content.on('keyup mouseup focus', function () {
            saveSelection();
            updateToolbar();
        });

        // Markeringen sparas varje gång den ändras, även när musknappen släpps
        // utanför fältet (t.ex. när man drar förbi radens slut)
        $(document).on('selectionchange', function () {
            var selection = window.getSelection();

            if (selection.rangeCount && content.contains(selection.anchorNode) && content.contains(selection.focusNode)) {
                saveSelection();
                updateToolbar();
            }
        });

        // Tab i en tabell flyttar till nästa cell
        $content.on('keydown', function (e) {
            // Ctrl+B/I/U ska ge <strong>/<em>/<u>, inte stilattribut
            if ((e.ctrlKey || e.metaKey) && /^[biu]$/i.test(e.key)) {
                try {
                    document.execCommand('styleWithCSS', false, false);
                } catch (err) {
                    // Äldre webbläsare
                }
            }

            if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
                e.preventDefault();
                sync();
                $form.trigger('submit');
                return;
            }

            if (e.key === 'Tab' && currentCell() && !e.isDefaultPrevented()) {
                var cells = Array.prototype.slice.call(currentCell().closest('table').querySelectorAll('th, td'));
                var next  = cells[cells.indexOf(currentCell()) + (e.shiftKey ? -1 : 1)];

                if (next) {
                    e.preventDefault();

                    var range = document.createRange();
                    range.selectNodeContents(next);
                    range.collapse(false);
                    window.getSelection().removeAllRanges();
                    window.getSelection().addRange(range);
                }
            }
        });

        // Klistra in: bilder laddas upp, annan HTML rensas, vanlig text behålls
        $content.on('paste', function (e) {
            var clipboard = e.originalEvent.clipboardData;

            if (!clipboard) {
                return;
            }

            var images = Array.prototype.filter.call(clipboard.files || [], function (file) {
                return /^image\//.test(file.type);
            });

            e.preventDefault();
            saveSelection();

            if (images.length) {
                uploadImages(images);
                return;
            }

            var html = clipboard.getData('text/html');

            if (html) {
                insertHtml(rteClean(html));
            } else {
                var text = clipboard.getData('text/plain');
                insertHtml(rteEscape(text).replace(/\r?\n/g, '<br>'));
            }
        });

        // Dra in bilder
        $content.on('dragover', function (e) {
            if (e.originalEvent.dataTransfer && Array.prototype.indexOf.call(e.originalEvent.dataTransfer.types, 'Files') !== -1) {
                e.preventDefault();
            }
        });

        $content.on('drop', function (e) {
            var files = e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer.files : [];

            if (files && files.length) {
                e.preventDefault();

                // Placera markören där bilden släpptes
                if (document.caretRangeFromPoint) {
                    var range = document.caretRangeFromPoint(e.originalEvent.clientX, e.originalEvent.clientY);

                    if (range) {
                        window.getSelection().removeAllRanges();
                        window.getSelection().addRange(range);
                    }
                }

                saveSelection();
                uploadImages(files);
            }
        });

        $(document).on('mousedown', function (e) {
            if (!$(e.target).closest($bar).length) {
                $bar.find('.rte-pop').prop('hidden', true);
            }
        });

        // Kontroll innan formuläret skickas (textfältet är inte längre obligatoriskt i HTML)
        $form.on('submit', function (e) {
            sync();

            if ($(textarea).is('[data-required]') && textarea.value === '' && !content.querySelector('img')) {
                e.preventDefault();
                e.stopImmediatePropagation();
                content.focus();
                $editor.addClass('rte-invalid');
            }
        });

        // Tomt efter skickad kommentar
        $form.on('reset', function () {
            content.innerHTML = '';
            sync();
        });

        if (textarea.hasAttribute('required')) {
            $(textarea).attr('data-required', '1');
        }

        // @-taggning i redigeraren
        attachMentions({
            element: content,
            form: $form,
            query: function () {
                var selection = window.getSelection();

                if (!selection.rangeCount || !selection.isCollapsed || !content.contains(selection.anchorNode)) {
                    return null;
                }

                var node = selection.anchorNode;

                if (node.nodeType !== 3) {
                    return null;
                }

                var match = node.nodeValue.slice(0, selection.anchorOffset).match(MENTION_PATTERN);

                return match ? match[2] : null;
            },
            replace: function (insert) {
                var selection = window.getSelection();
                var node      = selection.anchorNode;
                var offset    = selection.anchorOffset;
                var before    = node.nodeValue.slice(0, offset);
                var start     = before.lastIndexOf('@');

                node.nodeValue = before.slice(0, start) + insert + node.nodeValue.slice(offset);

                var range = document.createRange();
                range.setStart(node, start + insert.length);
                range.collapse(true);
                selection.removeAllRanges();
                selection.addRange(range);
                saveSelection();
                sync();
            },
            caret: function () {
                var selection = window.getSelection();
                var rect      = null;

                if (selection.rangeCount) {
                    var range = selection.getRangeAt(0).cloneRange();
                    range.collapse(true);
                    rect = range.getClientRects()[0] || null;
                }

                if (!rect) {
                    rect = content.getBoundingClientRect();
                    return { left: rect.left + 12, top: rect.top, bottom: rect.top + 24 };
                }

                return { left: rect.left, top: rect.top, bottom: rect.bottom };
            }
        });

        sync();
    }

    $('textarea.rich-input').each(initRichEditor);

    // ------------------------------------------------------------------
    // Notiser i menyn: klockan visar olästa, listan hämtas när den öppnas.
    // Antalet uppdateras varje minut medan sidan är öppen.
    // ------------------------------------------------------------------

    var $notif = $('.notif');

    if ($notif.length) {
        var $bell  = $notif.find('.notif-bell');
        var $panel = $notif.find('.notif-panel');
        var $count = $notif.find('.notif-count');
        var $list  = $notif.find('.notif-list');

        var setCount = function (unread) {
            $count.text(unread > 99 ? '99+' : unread).prop('hidden', !unread);
        };

        var renderNotifications = function (items) {
            $list.empty();

            if (!items.length) {
                $list.append($('<li class="notif-empty muted">').text($notif.data('empty')));
                return;
            }

            items.forEach(function (item) {
                var $link = $('<a class="notif-item">')
                    .attr('href', item.url)
                    .attr('data-id', item.id)
                    .attr('data-type', item.type)
                    .toggleClass('unread', item.unread);

                $link.append($('<span class="notif-text">').text(item.text));
                $link.append($('<span class="notif-subject">').text(item.subject));

                if (item.snippet && item.snippet !== item.subject) {
                    $link.append($('<span class="notif-snippet">').text(item.snippet));
                }

                $link.append($('<span class="notif-time muted">').text(item.ago));
                $list.append($('<li>').append($link));
            });
        };

        var closePanel = function () {
            $panel.prop('hidden', true);
            $bell.attr('aria-expanded', 'false');
        };

        $bell.on('click', function (e) {
            e.stopPropagation();

            if (!$panel.prop('hidden')) {
                closePanel();
                return;
            }

            $panel.prop('hidden', false);
            $bell.attr('aria-expanded', 'true');
            $list.html($('<li class="notif-empty muted">').text('...'));

            $.getJSON(baseUrl + '/api.php', { action: 'notifications' }).done(function (res) {
                setCount(res.unread);
                renderNotifications(res.notifications || []);
            });
        });

        // Klick på en notis: markera som läst och gå till ärendet
        $list.on('click', '.notif-item', function (e) {
            var href = this.href;
            var id   = $(this).data('id');

            if (!$(this).hasClass('unread') || ['inbox', 'approval'].indexOf($(this).data('type')) !== -1) {
                return;
            }

            e.preventDefault();
            api('notifications_read', { ids: [id] }).always(function () {
                window.location.href = href;
            });
        });

        $notif.on('click', '.notif-read-all', function (e) {
            e.stopPropagation();

            api('notifications_read', {}).done(function (res) {
                setCount(res.unread);
                // Inkorgsnotiser är olästa tills ärendet tas emot eller avvisas
                $list.find('.notif-item').not('[data-type="inbox"], [data-type="approval"]').removeClass('unread');
            });
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest($notif).length) {
                closePanel();
            }
        });

        $(document).on('keydown', function (e) {
            if (e.key === 'Escape') {
                closePanel();
            }
        });

        // Hur många olästa det var senast, så att nya notiser ger ett pling
        var lastUnread = parseInt($notif.find('.notif-count').text(), 10) || 0;

        setInterval(function () {
            $.getJSON(baseUrl + '/api.php', { action: 'notification_count' }).done(function (res) {
                if (res.unread > lastUnread) {
                    playPling();
                }

                lastUnread = res.unread;
                setCount(res.unread);
                setInboxCount(res.inbox);
            });
        }, 30000);
    }

    // ------------------------------------------------------------------
    // Bocka av beställda artiklar (operatörer)
    // ------------------------------------------------------------------

    $('table.order-lines').on('change', '.order-check', function () {
        var box    = this;
        var $table = $(box).closest('table');
        var $row   = $(box).closest('tr');

        box.disabled = true;

        api('set_ordered', {
            ticket_id: $table.data('ticket'),
            line_id: box.value,
            ordered: box.checked ? 1 : 0
        }).done(function (res) {
            box.checked = res.ordered;
            $row.toggleClass('is-ordered', res.ordered);
            $('.order-done').text($table.find('.order-check:checked').length);
        }).fail(function () {
            box.checked = !box.checked;
        }).always(function () {
            box.disabled = false;
        });
    });

    // ------------------------------------------------------------------
    // Pling vid nya notiser. Ljudet skapas i webbläsaren (ingen ljudfil).
    // Webbläsare tillåter ljud först när man har klickat någonstans på sidan.
    // ------------------------------------------------------------------

    var audioContext = null;

    function getAudioContext() {
        var Context = window.AudioContext || window.webkitAudioContext;

        if (!Context) {
            return null;
        }

        if (!audioContext) {
            audioContext = new Context();
        }

        return audioContext;
    }

    $(document).one('click keydown', function () {
        var context = getAudioContext();

        if (context && context.state === 'suspended') {
            context.resume();
        }
    });

    function playPling() {
        var context = getAudioContext();

        if (!context) {
            return;
        }

        if (context.state === 'suspended') {
            context.resume();
        }

        // Två korta toner, som en dörrklocka
        [[880, 0], [1320, 0.12]].forEach(function (tone) {
            var oscillator = context.createOscillator();
            var gain       = context.createGain();
            var start      = context.currentTime + tone[1];

            oscillator.type = 'sine';
            oscillator.frequency.value = tone[0];

            gain.gain.setValueAtTime(0.0001, start);
            gain.gain.exponentialRampToValueAtTime(0.25, start + 0.02);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.45);

            oscillator.connect(gain);
            gain.connect(context.destination);
            oscillator.start(start);
            oscillator.stop(start + 0.5);
        });
    }

    // ------------------------------------------------------------------
    // Sorterbara rubriker: hela cellen är klickbar, inte bara texten
    // ------------------------------------------------------------------

    $(document).on('click', 'th.sortable', function (e) {
        var link = $(this).find('a[href]').get(0);

        if (link && !$(e.target).closest('a').length) {
            window.location.href = link.href;
        }
    });

    $('#mobile-sort').on('change', function () {
        window.location.href = this.value;
    });

    // ------------------------------------------------------------------
    // Administration: textfält på en artikel i beställningskatalogen
    // ------------------------------------------------------------------

    // Kryssrutornas index måste följa raderna
    function renumberCatalogFields() {
        $('.catalog-field').each(function (index) {
            $(this).find('input[type=checkbox]').attr('name', 'field_required[' + index + ']');
        });
    }

    $(document).on('click', '.catalog-field-add', function () {
        var $list  = $('.catalog-fields');
        var $first = $list.find('.catalog-field').first();
        var $row   = $first.clone();

        $row.find('input[type=text]').val('');
        $row.find('input[type=checkbox]').prop('checked', true);
        $list.append($row);
        renumberCatalogFields();
        $row.find('input[type=text]').trigger('focus');
    });

    $(document).on('click', '.catalog-field-remove', function () {
        var $row = $(this).closest('.catalog-field');

        // Sista raden töms i stället för att tas bort
        if ($('.catalog-field').length === 1) {
            $row.find('input[type=text]').val('');
            return;
        }

        $row.remove();
        renumberCatalogFields();
    });

    // ------------------------------------------------------------------
    // Redigera en egen kommentar på plats
    // ------------------------------------------------------------------

    $(document).on('click', '.comment-edit', function () {
        var $article = $(this).closest('article');

        if ($article.find('.comment-edit-form').length) {
            return;
        }

        var $body     = $article.children('.comment-body');
        var $form     = $('<form class="form comment-edit-form"></form>');
        var $textarea = $('<textarea name="body" class="rich-input" rows="4" data-required="1"></textarea>');

        $textarea.val($article.attr('data-edit-text') || '');

        if ($article.attr('data-edit-html')) {
            $textarea.attr('data-html', $article.attr('data-edit-html'));
        }

        $form.append($textarea);
        $form.append(
            $('<div class="form-actions"></div>')
                .append($('<button type="button" class="btn comment-edit-cancel"></button>').text(t('Avbryt')))
                .append($('<button type="submit" class="btn btn-primary"></button>').text(t('Spara')))
        );

        $body.prop('hidden', true).after($form);
        $(this).prop('hidden', true);

        initRichEditor.call($textarea.get(0));
        $form.find('.rte-content').trigger('focus');
    });

    $(document).on('click', '.comment-edit-cancel', function () {
        var $article = $(this).closest('article');

        $article.find('.comment-edit-form').remove();
        $article.children('.comment-body').prop('hidden', false);
        $article.find('.comment-edit').prop('hidden', false);
    });

    $(document).on('submit', '.comment-edit-form', function (e) {
        e.preventDefault();

        // Redigeraren stoppar tomma kommentarer i sin egen kontroll
        if (e.isImmediatePropagationStopped()) {
            return;
        }

        var $form    = $(this);
        var $article = $form.closest('article');
        var data     = $form.serialize()
            + '&ticket_id=' + encodeURIComponent($('.ticket-page').data('ticket-id'))
            + '&comment_id=' + encodeURIComponent($article.data('comment'));

        $form.find('button').prop('disabled', true);

        api('edit_comment', data).done(function () {
            window.location.hash = 'comment-' + $article.data('comment');
            window.location.reload();
        }).fail(function () {
            $form.find('button').prop('disabled', false);
        });
    });

    // ------------------------------------------------------------------
    // Tvåstegsverifiering: QR-kod för autentiseringsappen (ritas här, CSP tillåter inga inbäddade skript)
    // ------------------------------------------------------------------

    $('.totp-qr[data-uri]').each(function () {
        if (typeof window.qrSvg === 'function') {
            this.innerHTML = window.qrSvg($(this).data('uri'), 200);
        }
    });

    // ------------------------------------------------------------------
    // Chefens godkännande av beställningar
    // ------------------------------------------------------------------

    $('.approval-approve').on('click', function () {
        var $button = $(this);

        $button.closest('.inbox-actions').find('button').prop('disabled', true);

        api('approval_approve', { ticket_id: $button.data('ticket') }).done(function () {
            window.location.reload();
        }).fail(function () {
            $button.closest('.inbox-actions').find('button').prop('disabled', false);
        });
    });

    var approvalDialog = document.getElementById('approval-reject-dialog');

    $('.approval-reject').on('click', function () {
        approvalDialog.showModal();
        $('#approval-message').trigger('focus');
    });

    $('.approval-cancel').on('click', function () {
        approvalDialog.close();
    });

    $('#approval-reject-form').on('submit', function (e) {
        e.preventDefault();

        var $form = $(this);

        $form.find('button').prop('disabled', true);

        api('approval_reject', {
            ticket_id: $('.approval-reject').data('ticket'),
            message: $('#approval-message').val()
        }).done(function () {
            window.location.reload();
        }).always(function () {
            $form.find('button').prop('disabled', false);
        });
    });

    // ------------------------------------------------------------------
    // Flervalsrullista: sammanfattning, sökfilter, stäng vid klick utanför
    // ------------------------------------------------------------------

    $('.multi-dd').each(function () {
        var $dd      = $(this);
        var $summary = $dd.find('.multi-dd-summary');

        function refresh() {
            var names = $dd.find('input:checked').map(function () {
                return $(this).siblings('span').text();
            }).get();

            if (!names.length) {
                $summary.text($summary.data('empty'));
            } else if (names.length <= 3) {
                $summary.text(names.join(', '));
            } else {
                $summary.text(String($summary.data('many')).replace('{n}', names.length));
            }
        }

        $dd.on('change', 'input[type=checkbox]', refresh);

        $dd.find('.multi-dd-filter').on('input', function () {
            var q = $(this).val().toLowerCase();

            $dd.find('.multi-dd-item').each(function () {
                $(this).toggle($(this).text().toLowerCase().indexOf(q) !== -1);
            });
        }).on('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
            }
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest($dd).length) {
                $dd.prop('open', false);
            }
        });

        refresh();
    });

    // ------------------------------------------------------------------
    // Bolag och leveransadresser: lägg till rad (admin) och adressval (beställning)
    // ------------------------------------------------------------------

    // Grupper från Entra ID: lägg till och ta bort regler
    $('#rule-add').on('click', function () {
        var tpl = document.getElementById('rule-row-template');

        $('#rule-rows').append(tpl.content.cloneNode(true));
        $('#rule-rows .rule-row:last-child input[type=text]').trigger('focus');
    });

    $('#rule-rows').on('click', '.rule-remove', function () {
        $(this).closest('.rule-row').remove();
    });

    $('#company-add').on('click', function () {
        var tpl = document.getElementById('company-row-template');

        $('#company-rows').append(tpl.content.cloneNode(true));
        $('#company-rows .company-row:last-child input[type=text]').trigger('focus');
    });

    (function () {
        var $block = $('#delivery-block');

        if (!$block.length) {
            return;
        }

        var addresses = $block.data('addresses') || {};
        var selected  = String($block.data('selected') || '');
        var $select   = $block.find('select');
        var $company  = $('#company');

        function fill() {
            var list = addresses[$company.val()] || [];

            $select.empty();
            $select.append($('<option>').val('').text($block.data('none')));

            list.forEach(function (address) {
                $select.append($('<option>').val(address).text(address));
            });

            if (list.indexOf(selected) !== -1) {
                $select.val(selected);
            }

            // Inga adresser för bolaget: dölj valet
            $block.prop('hidden', !list.length);
        }

        $company.on('change', function () {
            selected = '';
            fill();
        });

        fill();
    })();

    // ------------------------------------------------------------------
    // Personväljare i administrationen (grupper och behörigheter)
    // ------------------------------------------------------------------

    // Kan även anropas för väljare som läggs in senare: initUserSelect.call(element)
    function initUserSelect() {
        if ($(this).data('ready')) {
            return;
        }

        $(this).data('ready', true);

        var $select  = $(this);
        var name     = $select.data('name');
        var $chips   = $select.find('.user-select-chips');
        var $input   = $select.find('.user-select-input');
        var $results = $select.find('.user-select-results');
        var timer    = null;
        var active   = -1;

        function add(user) {
            if (!$chips.find('input[value="' + user.id + '"]').length) {
                var $chip = $('<span class="tag user-chip">').attr('title', user.email).text(user.name);

                $chip.append($('<input type="hidden">').attr('name', name).val(user.id));
                $chip.append($('<button type="button" class="chip-remove">').attr('aria-label', t('Ta bort')).html('&times;'));
                $chips.append($chip);
            }

            $input.val('').trigger('focus');
            $results.prop('hidden', true).empty();
        }

        $chips.on('click', '.chip-remove', function () {
            $(this).closest('.user-chip').remove();
        });

        $input.on('input', function () {
            clearTimeout(timer);

            timer = setTimeout(function () {
                var q = $input.val().trim();

                if (q === '') {
                    $results.prop('hidden', true).empty();
                    return;
                }

                $.getJSON(baseUrl + '/api.php', { action: 'search_users', q: q }).done(function (res) {
                    $results.empty();
                    active = -1;

                    (res.users || []).forEach(function (user) {
                        var $item = $('<li>').data('user', user);

                        $item.append($('<span class="ac-name">').text(user.name));
                        $item.append($('<span class="ac-email">').text(user.email));
                        $results.append($item);
                    });

                    $results.prop('hidden', !(res.users || []).length);
                });
            }, 150);
        });

        $input.on('keydown', function (e) {
            var $items = $results.children('li');

            if ($results.prop('hidden') || !$items.length) {
                return;
            }

            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                active = (active + (e.key === 'ArrowDown' ? 1 : -1) + $items.length) % $items.length;
                $items.removeClass('active').eq(active).addClass('active');
            } else if (e.key === 'Enter') {
                e.preventDefault();
                add($items.eq(Math.max(active, 0)).data('user'));
            } else if (e.key === 'Escape') {
                $results.prop('hidden', true);
            }
        });

        $results.on('mousedown', 'li', function (e) {
            e.preventDefault();
            add($(this).data('user'));
        });

        $input.on('blur', function () {
            setTimeout(function () {
                $results.prop('hidden', true);
            }, 150);
        });
    }

    $('.user-select').each(initUserSelect);

    // ------------------------------------------------------------------
    // Mobil: tabellerna i korten visas som staplade rader (CSS i app.css).
    // Varje cell får kolumnens rubrik som etikett.
    // Kan även anropas för tabeller som läggs in senare: stackTables(element)
    // ------------------------------------------------------------------
    function stackTables(root) {
        $(root).find('.table-wrap .table, .table-scroll .table').not('.tickets-table, .table-stack').each(function () {
            var labels = $(this).find('thead th').map(function () {
                return $(this).text().trim();
            }).get();

            if (!labels.length) {
                return;
            }

            $(this).addClass('table-stack').find('tbody tr').each(function () {
                $(this).children('td').each(function (index) {
                    if (labels[index] && !$(this).attr('colspan')) {
                        $(this).attr('data-label', labels[index]);
                    }
                });
            });
        });
    }

    stackTables(document);

    // ------------------------------------------------------------------
    // Beställ: "Beställs till" söker bland användarna medan man skriver.
    // Väljs ingen i listan går det att skriva en e-postadress i stället.
    // ------------------------------------------------------------------
    $('.recipient-select').each(function () {
        var $box     = $(this);
        var $input   = $box.find('#for_whom');
        var $id      = $box.find('#for_whom_id');
        var $results = $box.find('.recipient-results');
        var timer    = null;
        var active   = -1;

        function choose(user) {
            $input.val(user.name);
            $id.val(user.id);
            $results.prop('hidden', true).empty();

            // Visa personen som en bricka i stället för text i fältet
            $box.find('.recipient-chosen .avatar').text(user.name.charAt(0).toUpperCase());
            $box.find('.recipient-chosen-name').text(user.name);
            $box.find('.recipient-chosen-email').text(user.email);
            $box.addClass('has-choice');
        }

        // Krysset tar bort valet och lämnar ett tomt fält
        $box.on('click', '.recipient-clear', function () {
            $input.val('');
            $id.val('');
            $box.removeClass('has-choice');
            $input.trigger('focus');
        });

        $input.on('input', function () {
            // Ändras texten gäller inte längre det valda namnet
            $id.val('');
            clearTimeout(timer);

            timer = setTimeout(function () {
                var q = $input.val().trim();

                if (q.length < 2) {
                    $results.prop('hidden', true).empty();
                    return;
                }

                $.getJSON(baseUrl + '/api.php', { action: 'mention_users', q: q }).done(function (res) {
                    var users = res.users || [];

                    $results.empty();
                    active = -1;

                    users.forEach(function (user) {
                        var $item = $('<li>').data('user', user);

                        $item.append($('<span class="ac-name">').text(user.name));
                        $item.append($('<span class="ac-email">').text(user.email));
                        $results.append($item);
                    });

                    $results.prop('hidden', !users.length);
                });
            }, 150);
        });

        $input.on('keydown', function (e) {
            var $items = $results.children('li');

            if ($results.prop('hidden') || !$items.length) {
                return;
            }

            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                active = (active + (e.key === 'ArrowDown' ? 1 : -1) + $items.length) % $items.length;
                $items.removeClass('active').eq(active).addClass('active');
            } else if (e.key === 'Enter') {
                e.preventDefault();
                choose($items.eq(Math.max(active, 0)).data('user'));
            } else if (e.key === 'Escape') {
                $results.prop('hidden', true);
            }
        });

        $results.on('mousedown', 'li', function (e) {
            e.preventDefault();
            choose($(this).data('user'));
        });

        $input.on('blur', function () {
            setTimeout(function () {
                $results.prop('hidden', true);
            }, 150);
        });
    });

    // ------------------------------------------------------------------
    // Administration > Grupper: en grupp öppnas i en ruta i stället för en egen sida
    // ------------------------------------------------------------------

    var groupDialog = document.getElementById('group-dialog');

    if (groupDialog) {
        var $groupBody = $(groupDialog).find('.group-dialog-body');

        $(document).on('click', 'tr[data-group-url]', function (e) {
            // Vanliga klick öppnar rutan, Ctrl/Cmd-klick på länken öppnar sidan
            if (e.ctrlKey || e.metaKey) {
                return;
            }

            e.preventDefault();
            e.stopImmediatePropagation();

            $groupBody.html($('<p class="muted">').text(t('Hämtar...')));
            groupDialog.showModal();

            $.get($(this).data('group-url')).done(function (html) {
                $groupBody.html(html);
                $groupBody.find('.user-select').each(initUserSelect);
                stackTables($groupBody);
                $groupBody.find('input[name="name"]').trigger('focus');
            }).fail(function () {
                $groupBody.html($('<p class="alert alert-error">').text(t('Något gick fel. Försök igen.')));
            });
        });

        $(groupDialog).on('click', '.group-dialog-close', function () {
            groupDialog.close();
        });

        // Klick utanför rutan stänger den
        groupDialog.addEventListener('click', function (e) {
            if (e.target === groupDialog) {
                groupDialog.close();
            }
        });
    }

    // ------------------------------------------------------------------
    // Inkorgen: ta emot eller avvisa nya ärenden
    // ------------------------------------------------------------------

    function setInboxCount(count) {
        var $badge = $('.inbox-count');

        if (!$badge.length || count === undefined) {
            return;
        }

        $badge.text(count).prop('hidden', !count);
    }

    // Efter mottagning: på inkorgen försvinner kortet, på ärendesidan laddas sidan om
    function inboxDone($button, res) {
        setInboxCount(res.inbox);

        var $item = $button.closest('.inbox-item');

        if (!$item.length) {
            window.location.reload();
            return;
        }

        $item.slideUp(150, function () {
            $item.remove();

            if (!$('.inbox-item').length) {
                window.location.reload();
            }
        });
    }

    var inboxAcceptDialog = document.getElementById('inbox-accept-dialog');
    var $inboxAcceptButton = null;

    // ------------------------------------------------------------------
    // Inkorgen: hela ärendet i en ruta, med kategori, prioritet och handläggare
    // ------------------------------------------------------------------
    var inboxViewDialog = document.getElementById('inbox-view-dialog');
    var $inboxViewItem  = null;

    function openInboxView($item, assignToMe) {
        var $actions   = $item.find('.inbox-actions');
        var $form      = $('#inbox-view-form');
        var categories = String($actions.data('categories') || '').split(',');
        var ticketId   = $item.data('ticket');
        var template   = $item.find('template.inbox-view-content').get(0);

        $inboxViewItem = $item;

        $('.inbox-view-main').empty().append(document.importNode(template.content, true));

        // Bildvisaren ligger under rutan, så bilder öppnas i en ny flik här
        $('.inbox-view-main a.lightbox').removeClass('lightbox').attr({ target: '_blank', rel: 'noopener' });

        $form[0].reset();
        $form.find('input[name=ticket_id]').val(ticketId);
        $form.find('select[name=priority]').val($actions.data('priority') || 'normal');
        $form.find('select[name=assignee_id]').val(
            assignToMe ? $form.find('select[name=assignee_id] option').eq(1).val() : String($actions.data('assignee') || '0') === '0' ? '' : String($actions.data('assignee'))
        );
        $form.find('input[name="category_ids[]"]').each(function () {
            this.checked = categories.indexOf(this.value) !== -1;
        });
        $form.find('.inbox-view-open').attr('href', baseUrl + '/ticket.php?id=' + encodeURIComponent(ticketId));

        inboxViewDialog.showModal();
        $('.inbox-view-main').scrollTop(0);
    }

    if (inboxViewDialog) {
        // Klick på ärendet (men inte på knapparna) öppnar rutan
        $(document).on('click', '.inbox-item', function (e) {
            if ($(e.target).closest('button, .inbox-actions, a:not(.inbox-subject)').length) {
                return;
            }

            // Ctrl/Cmd-klick på rubriken öppnar ärendesidan som vanligt
            if ($(e.target).closest('.inbox-subject').length && (e.ctrlKey || e.metaKey || e.shiftKey)) {
                return;
            }

            e.preventDefault();
            openInboxView($(this), false);
        });

        $(document).on('keydown', '.inbox-item', function (e) {
            if ((e.key === 'Enter' || e.key === ' ') && e.target === this) {
                e.preventDefault();
                openInboxView($(this), false);
            }
        });

        $(document).on('click', '.inbox-view-close', function () {
            inboxViewDialog.close();
        });

        $(document).on('click', '.inbox-view-reject', function () {
            var $item = $inboxViewItem;

            inboxViewDialog.close();
            $item.find('.inbox-reject').trigger('click');
        });

        $('#inbox-view-form').on('submit', function (e) {
            e.preventDefault();

            var $form = $(this);

            $form.find('button').prop('disabled', true);

            api('inbox_accept', $form.serialize()).done(function (res) {
                inboxViewDialog.close();
                inboxDone($inboxViewItem.find('.inbox-accept').first(), res);
            }).always(function () {
                $form.find('button').prop('disabled', false);
            });
        });
    }

    // Skapa ärende: operatören väljer kategori och prioritet i en dialog först
    $(document).on('click', '.inbox-accept', function () {
        var $button  = $(this);
        var $actions = $button.closest('.inbox-actions');

        // På inkorgen öppnas hela ärendet i rutan
        if (inboxViewDialog && $button.closest('.inbox-item').length) {
            openInboxView($button.closest('.inbox-item'), !!$button.data('assign'));
            return;
        }

        if (!inboxAcceptDialog) {
            $actions.find('button').prop('disabled', true);

            api('inbox_accept', {
                ticket_id: $button.data('ticket'),
                assign: $button.data('assign') ? 1 : 0
            }).done(function (res) {
                inboxDone($button, res);
            }).fail(function () {
                $actions.find('button').prop('disabled', false);
            });
            return;
        }

        $inboxAcceptButton = $button;

        var $form      = $('#inbox-accept-form');
        var categories = String($actions.data('categories') || '').split(',');
        var label      = $button.text();

        $form[0].reset();
        $form.find('input[name=ticket_id]').val($button.data('ticket'));
        $form.find('input[name=assign]').val($button.data('assign') ? 1 : 0);
        $form.find('select[name=priority]').val($actions.data('priority') || 'normal');
        $form.find('input[name="category_ids[]"]').each(function () {
            this.checked = categories.indexOf(this.value) !== -1;
        });
        $form.find('h3').text(label);
        $form.find('.inbox-accept-submit').text(label);

        inboxAcceptDialog.showModal();
    });

    $(document).on('click', '.inbox-accept-cancel', function () {
        inboxAcceptDialog.close();
    });

    $('#inbox-accept-form').on('submit', function (e) {
        e.preventDefault();

        var $form = $(this);

        $form.find('button').prop('disabled', true);

        api('inbox_accept', $form.serialize()).done(function (res) {
            inboxAcceptDialog.close();
            inboxDone($inboxAcceptButton, res);
        }).always(function () {
            $form.find('button').prop('disabled', false);
        });
    });

    // ------------------------------------------------------------------
    // Tidrapportering på ärendet
    // ------------------------------------------------------------------
    // Tidrader: flera rader kan fyllas i och sparas på en gång
    function updateTimeRows($form) {
        var $rows = $form.find('.time-row');

        $rows.find('.time-row-remove').prop('hidden', $rows.length < 2);
    }

    $('.time-form').on('click', '.time-row-add', function () {
        var $form = $(this).closest('.time-form');
        var $last = $form.find('.time-row').last();
        var $row  = $last.clone();

        $row.find('[name=time], [name=note]').val('');
        $row.find('[name=date]').val($last.find('[name=date]').val());
        $form.find('.time-rows').append($row);
        updateTimeRows($form);
        $row.find('[name=time]').trigger('focus');
    });

    $('.time-form').on('click', '.time-row-remove', function () {
        var $form = $(this).closest('.time-form');

        $(this).closest('.time-row').remove();
        updateTimeRows($form);
    });

    $('.time-form').on('submit', function (e) {
        e.preventDefault();

        var $form = $(this);
        var rows  = [];

        $form.find('.time-row').each(function () {
            var $row = $(this);
            var row  = {
                time: $.trim($row.find('[name=time]').val()),
                date: $row.find('[name=date]').val(),
                note: $.trim($row.find('[name=note]').val())
            };

            // Helt tomma rader hoppas över
            if (row.time !== '' || row.note !== '') {
                rows.push(row);
            }
        });

        if (!rows.length) {
            $form.find('[name=time]').first().trigger('focus');
            return;
        }

        var $button = $form.find('button[type=submit]').prop('disabled', true);

        api('add_time', {
            ticket_id: ticketId,
            rows: JSON.stringify(rows)
        }).done(function () {
            window.location.reload();
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    $('.time-list').on('click', '.time-delete', function () {
        var id = $(this).data('id');

        uiConfirm(t('Ta bort tiden?')).done(function (ok) {
            if (!ok) {
                return;
            }

            api('delete_time', { ticket_id: ticketId, entry_id: id }).done(function () {
                window.location.reload();
            });
        });
    });

    // ------------------------------------------------------------------
    // Slå ihop ärenden: operatören anger ett nummer, ser vilket ärende det är
    // och bekräftar
    // ------------------------------------------------------------------
    var mergeDialog = document.getElementById('merge-dialog');

    if (mergeDialog) {
        var $mergeForm    = $('#merge-form');
        var $mergePreview = $mergeForm.find('.merge-preview');
        var $mergeSubmit  = $mergeForm.find('button[type=submit]');
        var mergeTimer    = null;
        var mergeTarget   = null;

        $(document).on('click', '.merge-open', function () {
            $mergeForm[0].reset();
            $mergePreview.prop('hidden', true).empty();
            $mergeSubmit.prop('disabled', true);
            mergeTarget = null;
            mergeDialog.showModal();
            $('#merge-target').trigger('focus');
        });

        $mergeForm.on('click', '.merge-cancel', function () {
            mergeDialog.close();
        });

        $('#merge-target').on('input', function () {
            var value = $.trim($(this).val()).replace(/^#/, '');

            clearTimeout(mergeTimer);
            mergeTarget = null;
            $mergeSubmit.prop('disabled', true);

            if (!/^\d+$/.test(value)) {
                $mergePreview.prop('hidden', true).empty();
                return;
            }

            mergeTimer = setTimeout(function () {
                $.ajax({
                    url: baseUrl + '/api.php?action=merge_preview',
                    method: 'POST',
                    data: { ticket_id: $mergeForm.find('[name=ticket_id]').val(), target: value },
                    dataType: 'json'
                }).done(function (res) {
                    var ticket = res.ticket;
                    var $line  = $('<div>');

                    $line.append($('<strong>').text('#' + ticket.id + ' ' + ticket.subject));
                    $line.append($('<div>').text(ticket.requester + ' · ' + ticket.status));

                    if (ticket.merged) {
                        $line.append($('<div class="error-text">').text(t('Ärendet är redan sammanslaget med #{id}. Välj det ärendet i stället.').replace('{id}', ticket.merged)));
                    } else {
                        mergeTarget = ticket.id;
                        $mergeSubmit.prop('disabled', false);
                    }

                    $mergePreview.empty().append($line).prop('hidden', false);
                }).fail(function (xhr) {
                    var message = (xhr.responseJSON && xhr.responseJSON.error) || t('Ärendet finns inte.');

                    $mergePreview.empty().append($('<div class="error-text">').text(message)).prop('hidden', false);
                });
            }, 250);
        });

        $mergeForm.on('submit', function (e) {
            e.preventDefault();

            if (!mergeTarget) {
                return;
            }

            $mergeSubmit.prop('disabled', true);

            api('merge', { ticket_id: $mergeForm.find('[name=ticket_id]').val(), target: mergeTarget }).done(function (res) {
                window.location.href = res.url;
            }).always(function () {
                $mergeSubmit.prop('disabled', false);
            });
        });
    }

    var inboxRejectDialog = document.getElementById('inbox-reject-dialog');
    var $inboxRejectButton = null;

    $(document).on('click', '.inbox-reject', function () {
        if (!inboxRejectDialog) {
            return;
        }

        $inboxRejectButton = $(this);

        var $form = $('#inbox-reject-form');

        $form[0].reset();
        $form.find('input[name=ticket_id]').val($inboxRejectButton.data('ticket'));
        inboxRejectDialog.showModal();
        $form.find('textarea').trigger('focus');
    });

    $(document).on('click', '.inbox-reject-cancel', function () {
        inboxRejectDialog.close();
    });

    $('#inbox-reject-form').on('submit', function (e) {
        e.preventDefault();

        var $form = $(this);

        $form.find('button').prop('disabled', true);

        api('inbox_reject', $form.serialize()).done(function (res) {
            inboxRejectDialog.close();
            inboxDone($inboxRejectButton, res);
        }).always(function () {
            $form.find('button').prop('disabled', false);
        });
    });

    // ------------------------------------------------------------------
    // Checklista på ärendet
    // ------------------------------------------------------------------

    function renderChecklist($card, items) {
        var editable = $card.data('editable') === 1 || $card.data('editable') === '1';
        var $list    = $card.find('.checklist').empty();
        var done     = 0;

        items.forEach(function (item) {
            if (item.done) {
                done++;
            }

            var $li = $('<li>').attr('data-id', item.id).toggleClass('is-done', item.done);
            var $label = $('<label>').attr('title', item.info);

            $('<input type="checkbox" class="checklist-check">')
                .prop('checked', item.done)
                .prop('disabled', !editable)
                .appendTo($label);
            $('<span class="checklist-title">').text(item.title).appendTo($label);
            $li.append($label);

            if (editable) {
                $('<button type="button" class="checklist-delete">')
                    .attr({ title: t('Ta bort'), 'aria-label': t('Ta bort') })
                    .html('&times;')
                    .appendTo($li);
            }

            $list.append($li);
        });

        $card.find('.checklist-done').text(done);
        $card.find('.checklist-total').text(items.length);
        $card.toggleClass('is-empty', items.length === 0 && !$card.hasClass('is-adding'));
    }

    $(document).on('click', '.checklist-start', function () {
        var $card = $(this).closest('.checklist-card');

        $card.addClass('is-adding').removeClass('is-empty');
        $card.find('.checklist-add input').trigger('focus');
    });

    $(document).on('submit', '.checklist-add', function (e) {
        e.preventDefault();

        var $form  = $(this);
        var $card  = $form.closest('.checklist-card');
        var $input = $form.find('input[name=title]');
        var title  = $.trim($input.val());

        if (!title) {
            return;
        }

        $input.prop('disabled', true);

        api('checklist_add', { ticket_id: $card.data('ticket'), title: title }).done(function (res) {
            $input.val('');
            renderChecklist($card, res.items);
        }).always(function () {
            $input.prop('disabled', false).trigger('focus');
        });
    });

    $(document).on('change', '.checklist-check', function () {
        var box   = this;
        var $card = $(box).closest('.checklist-card');

        box.disabled = true;

        api('checklist_toggle', {
            ticket_id: $card.data('ticket'),
            item_id: $(box).closest('li').data('id'),
            done: box.checked ? 1 : 0
        }).done(function (res) {
            renderChecklist($card, res.items);
        }).fail(function () {
            box.checked = !box.checked;
            box.disabled = false;
        });
    });

    $(document).on('click', '.checklist-delete', function () {
        var $li   = $(this).closest('li');
        var $card = $li.closest('.checklist-card');

        api('checklist_delete', { ticket_id: $card.data('ticket'), item_id: $li.data('id') }).done(function (res) {
            renderChecklist($card, res.items);
        });
    });

    // ------------------------------------------------------------------
    // Ärendelistan filtreras direkt när man ändrar ett val.
    // Sökfältet filtrerar en stund efter att man slutat skriva (eller vid Enter),
    // och markören står kvar i fältet efter omladdningen.
    // ------------------------------------------------------------------

    var $autoFilter = $('form.auto-filter');

    if ($autoFilter.length) {
        var filterTimer = null;
        var $search     = $autoFilter.find('input[type=search]');
        var lastSearch  = $search.val();

        var submitFilters = function (fromSearch) {
            try {
                window.sessionStorage.setItem('helpdesk.refocusSearch', fromSearch ? '1' : '');
            } catch (e) {
                // Utan sessionStorage tappar sökfältet bara fokus
            }

            $autoFilter.trigger('submit');
        };

        $autoFilter.on('change', 'select', function () {
            submitFilters(false);
        });

        $search.on('input', function () {
            clearTimeout(filterTimer);
            filterTimer = setTimeout(function () {
                if ($search.val() !== lastSearch) {
                    submitFilters(true);
                }
            }, 600);
        });

        // Rensa-krysset i sökfältet
        $search.on('search', function () {
            if ($search.val() === '' && lastSearch !== '') {
                submitFilters(true);
            }
        });

        try {
            if (window.sessionStorage.getItem('helpdesk.refocusSearch') === '1') {
                window.sessionStorage.removeItem('helpdesk.refocusSearch');

                var input = $search.get(0);
                var end   = input.value.length;

                input.focus();
                input.setSelectionRange(end, end);
            }
        } catch (e) {
            // Ignorera
        }
    }

    // ------------------------------------------------------------------
    // Sorterbara listor i formulär (t.ex. katalogens kategorier).
    // Ordningen följer med när formuläret skickas, eftersom fälten
    // ligger i listans ordning.
    // ------------------------------------------------------------------

    $('.sortable-list').each(function () {
        var $sortList = $(this);
        var dragging  = null;

        $sortList.on('click', '.move-up, .move-down', function (e) {
            e.preventDefault();

            var $item = $(this).closest('li');

            if ($(this).hasClass('move-up')) {
                $item.prev().before($item);
            } else {
                $item.next().after($item);
            }
        });

        // Dra bara från handtaget, så att textfälten går att markera som vanligt
        $sortList.on('mousedown', 'li', function (e) {
            this.draggable = $(e.target).closest('.drag-handle').length > 0;
        });

        $sortList.on('dragstart', 'li', function (e) {
            dragging = this;
            $(this).addClass('dragging');
            e.originalEvent.dataTransfer.effectAllowed = 'move';
            e.originalEvent.dataTransfer.setData('text/plain', '');
        });

        $sortList.on('dragover', 'li', function (e) {
            if (!dragging || dragging === this) {
                return;
            }

            e.preventDefault();

            var rect = this.getBoundingClientRect();

            if (e.originalEvent.clientY > rect.top + rect.height / 2) {
                $(this).after(dragging);
            } else {
                $(this).before(dragging);
            }
        });

        $sortList.on('dragend', 'li', function () {
            $(this).removeClass('dragging');
            dragging = null;
        });
    });

    // Administration → Kategorier: ta bort en kategori och välj vart ärendena flyttas
    var categoryDeleteDialog = document.getElementById('category-delete-dialog');

    $(document).on('click', '.category-delete', function () {
        if (!categoryDeleteDialog) {
            return;
        }

        var $button = $(this);
        var $dialog = $(categoryDeleteDialog);
        var id      = String($button.data('id'));
        var count   = parseInt($button.data('count'), 10) || 0;
        var $select = $dialog.find('select[name="move_to"]');

        $dialog.find('input[name="id"]').val(id);
        $dialog.find('.category-delete-name').text('"' + $button.data('name') + '"');

        // Kategorin som tas bort går inte att välja som mål
        $select.find('option').each(function () {
            var self = $(this).val() === id;

            $(this).prop('hidden', self).prop('disabled', self);
        });

        $select.val('0');

        $dialog.find('.category-delete-text').text(
            t('{count} ärenden har kategorin. Välj vilken kategori de ska få i stället.').replace('{count}', count)
        );
        $dialog.find('.category-delete-move').toggle(count > 0);
        $dialog.find('.category-delete-empty').toggle(count === 0);

        categoryDeleteDialog.showModal();
    });

    $(document).on('click', '.category-delete-cancel', function () {
        categoryDeleteDialog.close();
    });

    // Knappar med data-confirm frågar innan formuläret skickas
    $(document).on('click', 'button[data-confirm]', function (e) {
        var button = this;

        if ($(button).data('confirmed')) {
            $(button).removeData('confirmed');
            return;
        }

        e.preventDefault();
        e.stopImmediatePropagation();

        uiConfirm($(button).data('confirm')).done(function (ok) {
            if (ok) {
                $(button).data('confirmed', true);
                button.click();
            }
        });
    });

    // Utseende: visa värdet för nedtoning medan man drar
    $('.branding-form #dim').on('input', function () {
        $('.branding-form .dim-value').text(this.value);
    });

    // ------------------------------------------------------------------
    // Planera en tid på ärendet (dialog med deltagare och påminnelser)
    // ------------------------------------------------------------------

    var scheduleDialog = document.getElementById('schedule-dialog');

    if (scheduleDialog) {
        var $scheduleForm = $('#schedule-form');
        var $chips        = $scheduleForm.find('.user-picker-chips');
        var $search       = $scheduleForm.find('.user-picker-input');
        var $results      = $scheduleForm.find('.user-picker-results');
        var searchTimer   = null;

        var addChip = function (user) {
            if ($chips.find('input[value="' + user.id + '"]').length) {
                return;
            }

            var $chip = $('<span class="tag user-chip">').text(user.name);

            $chip.append($('<input type="hidden" name="user_ids[]">').val(user.id));
            $chip.append($('<button type="button" class="chip-remove" aria-label="' + t('Ta bort') + '">&times;</button>'));
            $chips.append($chip);
        };

        // Förifyllda datum: närmaste hela timme
        var localValue = function (date) {
            var pad = function (n) { return (n < 10 ? '0' : '') + n; };

            return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
                + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
        };

        var openSchedule = function (data) {
            $scheduleForm.get(0).reset();
            $chips.empty();
            $results.prop('hidden', true).empty();

            var next = new Date();
            next.setMinutes(0, 0, 0);
            next.setHours(next.getHours() + 1);

            data = data || {
                id: '',
                title: '',
                starts_at: localValue(next),
                ends_at: '',
                note: '',
                users: $(scheduleDialog).data('default-users') || [],
                reminders: $(scheduleDialog).data('default-reminders') || []
            };

            $scheduleForm.find('[name=schedule_id]').val(data.id);
            $scheduleForm.find('[name=title]').val(data.title);
            $scheduleForm.find('[name=starts_at]').val(data.starts_at);
            $scheduleForm.find('[name=ends_at]').val(data.ends_at);
            $scheduleForm.find('[name=note]').val(data.note);
            $scheduleForm.find('[name="reminders[]"]').each(function () {
                this.checked = data.reminders.indexOf(Number(this.value)) !== -1;
            });

            (data.users || []).forEach(addChip);

            $('#schedule-dialog-title').text(data.id ? t('Ändra planerad tid') : t('Planera'));
            scheduleDialog.showModal();
        };

        $('.schedule-new').on('click', function () {
            openSchedule(null);
        });

        $('.schedule-edit').on('click', function () {
            openSchedule($(this).data('schedule'));
        });

        $scheduleForm.on('click', '.schedule-cancel', function () {
            scheduleDialog.close();
        });

        $chips.on('click', '.chip-remove', function () {
            $(this).closest('.user-chip').remove();
        });

        // Sök personer att lägga till
        $search.on('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                var q = $search.val().trim();

                $.getJSON(baseUrl + '/api.php', { action: 'mention_users', q: q }).done(function (res) {
                    $results.empty();

                    (res.users || []).forEach(function (user) {
                        var $item = $('<li class="mention-item">').data('user', user);

                        $item.append($('<strong>').text(user.name));
                        $item.append($('<span class="muted small">').text(user.email));
                        $results.append($item);
                    });

                    $results.prop('hidden', !(res.users || []).length);
                });
            }, 150);
        });

        $search.on('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();

                var first = $results.children().first();

                if (first.length) {
                    addChip(first.data('user'));
                    $search.val('');
                    $results.prop('hidden', true).empty();
                }
            }
        });

        $results.on('mousedown', '.mention-item', function (e) {
            e.preventDefault();
            addChip($(this).data('user'));
            $search.val('').trigger('focus');
            $results.prop('hidden', true).empty();
        });

        $search.on('blur', function () {
            setTimeout(function () {
                $results.prop('hidden', true);
            }, 150);
        });

        $scheduleForm.on('submit', function (e) {
            e.preventDefault();

            var data = new FormData(this);
            data.append('ticket_id', ticketId);

            var $button = $scheduleForm.find('button[type=submit]').prop('disabled', true);

            $.ajax({
                url: baseUrl + '/api.php?action=save_schedule',
                method: 'POST',
                data: data,
                processData: false,
                contentType: false,
                dataType: 'json'
            }).done(function () {
                window.location.reload();
            }).fail(function (xhr) {
                uiAlert((xhr.responseJSON && xhr.responseJSON.error) || t('Något gick fel. Försök igen.'));
                $button.prop('disabled', false);
            });
        });

        $('.schedule-delete').on('click', function () {
            var scheduleId = $(this).data('id');

            uiConfirm(t('Ta bort den planerade tiden?')).done(function (ok) {
                if (!ok) {
                    return;
                }

                api('delete_schedule', { ticket_id: ticketId, schedule_id: scheduleId }).done(function () {
                    window.location.reload();
                });
            });
        });
    }


    // ------------------------------------------------------------------
    // Moduler: reglaget sparar direkt
    // ------------------------------------------------------------------
    $(document).on('change', '.module-switch', function () {
        var $switch = $(this);
        var form    = $switch.closest('form').get(0);
        var message = $switch.data('confirm-off');

        if ($switch.prop('checked') || !message) {
            form.submit();
            return;
        }

        uiConfirm(message).done(function (ok) {
            if (ok) {
                form.submit();
            } else {
                $switch.prop('checked', true);
            }
        });
    });


    // ------------------------------------------------------------------
    // Datum och tid: alltid ÅÅÅÅ-MM-DD och 24-timmars TT:MM, oavsett
    // webbläsarens språk. Webbläsarens egna datumfält följer dess språk
    // (t.ex. 12/12/2026), så de byts mot textfält med en egen kalender.
    // ------------------------------------------------------------------
    var dateLocale = document.documentElement.lang || 'sv';

    function pad2(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function isoDate(date) {
        return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate());
    }

    // "2026-12-12", "2026/12/12", "2026.12.12" eller "20261212" => "2026-12-12"
    function normalizeDate(value) {
        var m = $.trim(value).match(/^(\d{4})[-\/.]?(\d{1,2})[-\/.]?(\d{1,2})$/);

        if (!m) {
            return null;
        }

        var date = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));

        if (date.getMonth() !== Number(m[2]) - 1) {
            return null;
        }

        return isoDate(date);
    }

    // "8", "830", "8:30", "08.30" => "08:30"
    function normalizeTime(value) {
        var v = $.trim(value).replace('.', ':');
        var m = v.match(/^(\d{1,2})(?::?(\d{2}))?$/);

        if (!m || Number(m[1]) > 23 || Number(m[2] || 0) > 59) {
            return null;
        }

        return pad2(Number(m[1])) + ':' + (m[2] || '00');
    }

    function normalizeField(input) {
        var kind  = input.getAttribute('data-kind');
        var value = $.trim(input.value);
        var result;

        if (value === '') {
            input.setCustomValidity('');
            return;
        }

        if (kind === 'time') {
            result = normalizeTime(value);
        } else if (kind === 'datetime') {
            var parts = value.split(/[ T]+/);
            var date  = normalizeDate(parts[0]);
            var time  = normalizeTime(parts[1] || '00:00');

            result = date && time ? date + ' ' + time : null;
        } else {
            result = normalizeDate(value);

            if (result && input.getAttribute('data-max') && result > input.getAttribute('data-max')) {
                result = null;
            }
        }

        if (result) {
            input.value = result;
            input.setCustomValidity('');
        } else {
            input.setCustomValidity(kind === 'time'
                ? t('Ange tid som TT:MM.')
                : (kind === 'datetime' ? t('Ange datum och tid som ÅÅÅÅ-MM-DD TT:MM.') : t('Ange datum som ÅÅÅÅ-MM-DD.')));
        }
    }

    // Kod som sätter värden med .val() kan ge "2026-12-12T09:00"
    var textValHook = $.valHooks.text || {};

    $.valHooks.text = $.extend({}, textValHook, {
        set: function (el, value) {
            if (el.getAttribute('data-kind') === 'datetime' && typeof value === 'string') {
                el.value = value.replace('T', ' ').slice(0, 16);
                return true;
            }

            // undefined: jQuery sätter värdet som vanligt
            return textValHook.set ? textValHook.set(el, value) : undefined;
        }
    });

    function enhanceDateFields(root) {
        $(root).find('input[type=date], input[type=datetime-local], input[type=time]').each(function () {
            var input = this;
            var type  = input.type;
            var kind  = type === 'date' ? 'date' : (type === 'time' ? 'time' : 'datetime');
            var value = input.value;

            input.setAttribute('data-kind', kind);

            if (input.getAttribute('max')) {
                input.setAttribute('data-max', input.getAttribute('max').slice(0, 10));
            }

            if (input.getAttribute('min')) {
                input.setAttribute('data-min', input.getAttribute('min').slice(0, 10));
            }

            input.type = 'text';
            input.removeAttribute('max');
            input.removeAttribute('min');
            input.setAttribute('autocomplete', 'off');
            input.setAttribute('inputmode', 'numeric');
            input.setAttribute('placeholder', kind === 'time' ? t('TT:MM') : (kind === 'date' ? t('ÅÅÅÅ-MM-DD') : t('ÅÅÅÅ-MM-DD TT:MM')));
            input.className = (input.className + ' date-input').trim();
            input.value = kind === 'datetime' ? value.replace('T', ' ').slice(0, 16) : value;

            if (kind === 'time') {
                return;
            }

            var $wrap = $('<span class="date-field"></span>');

            $(input).wrap($wrap);
            $(input).after(
                $('<button type="button" class="date-pick"></button>')
                    .attr('aria-label', t('Välj datum'))
                    .attr('title', t('Välj datum'))
                    .html('<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" '
                        + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/>'
                        + '<path d="M16 2v4M8 2v4M3 10h18"/></svg>')
            );
        });
    }

    enhanceDateFields(document);

    $(document).on('blur change', 'input.date-input', function () {
        normalizeField(this);
    });

    // Kalendern
    var $datePopup  = null;
    var dateTarget  = null;
    var dateShown   = null;

    function closeDatePopup() {
        if ($datePopup) {
            $datePopup.remove();
            $datePopup = null;
            dateTarget = null;
        }
    }

    function renderDatePopup() {
        var year     = dateShown.getFullYear();
        var month    = dateShown.getMonth();
        var first    = new Date(year, month, 1);
        var offset   = (first.getDay() + 6) % 7;
        var days     = new Date(year, month + 1, 0).getDate();
        var selected = normalizeDate((dateTarget.value || '').slice(0, 10));
        var today    = isoDate(new Date());
        var max      = dateTarget.getAttribute('data-max');
        var min      = dateTarget.getAttribute('data-min');
        var title    = new Intl.DateTimeFormat(dateLocale, { month: 'long', year: 'numeric' }).format(first);
        var html     = '';

        html += '<div class="date-popup-head">';
        html += '<button type="button" class="date-nav" data-step="-1" aria-label="' + t('Föregående månad') + '">&lsaquo;</button>';
        html += '<strong>' + $('<span>').text(title).html() + '</strong>';
        html += '<button type="button" class="date-nav" data-step="1" aria-label="' + t('Nästa månad') + '">&rsaquo;</button>';
        html += '</div><div class="date-grid">';

        for (var w = 0; w < 7; w++) {
            // 2024-01-01 är en måndag
            var dayName = new Intl.DateTimeFormat(dateLocale, { weekday: 'short' }).format(new Date(2024, 0, 1 + w));

            html += '<span class="date-weekday">' + $('<span>').text(dayName.replace('.', '')).html() + '</span>';
        }

        for (var e = 0; e < offset; e++) {
            html += '<span></span>';
        }

        for (var d = 1; d <= days; d++) {
            var iso      = year + '-' + pad2(month + 1) + '-' + pad2(d);
            var disabled = (max && iso > max) || (min && iso < min);
            var classes  = 'date-day' + (iso === selected ? ' selected' : '') + (iso === today ? ' today' : '');

            html += '<button type="button" class="' + classes + '" data-date="' + iso + '"' + (disabled ? ' disabled' : '') + '>' + d + '</button>';
        }

        html += '</div><div class="date-popup-foot">';
        html += '<button type="button" class="btn btn-small date-today"' + (max && today > max ? ' disabled' : '') + '>' + t('Idag') + '</button>';
        html += '</div>';

        $datePopup.html(html);
    }

    function openDatePopup(input) {
        closeDatePopup();

        dateTarget = input;

        var current = normalizeDate((input.value || '').slice(0, 10));
        var base    = current ? current.split('-') : null;

        dateShown = base ? new Date(Number(base[0]), Number(base[1]) - 1, 1) : new Date();
        dateShown.setDate(1);

        $datePopup = $('<div class="date-popup" role="dialog"></div>').attr('aria-label', t('Välj datum'));
        renderDatePopup();

        // I en öppen <dialog> måste kalendern ligga i dialogen för att synas
        var $host = $(input).closest('dialog[open]');

        $datePopup.appendTo($host.length ? $host : document.body);

        var rect      = input.getBoundingClientRect();
        var hostRect  = $host.length ? $host.get(0).getBoundingClientRect() : { left: -window.scrollX, top: -window.scrollY };
        var width     = $datePopup.outerWidth();
        var left      = Math.min(rect.left, window.innerWidth - width - 8) - hostRect.left;
        var below     = rect.bottom + 4 - hostRect.top;

        $datePopup.css({ left: Math.max(8 - hostRect.left, left), top: below });
    }

    $(document).on('click', '.date-pick', function (e) {
        e.preventDefault();
        e.stopPropagation();

        var input = $(this).siblings('input.date-input').get(0);

        if (dateTarget === input) {
            closeDatePopup();
        } else {
            openDatePopup(input);
        }
    });

    $(document).on('click', '.date-popup', function (e) {
        e.stopPropagation();
    });

    $(document).on('click', '.date-popup .date-nav', function () {
        dateShown.setMonth(dateShown.getMonth() + Number($(this).data('step')));
        renderDatePopup();
    });

    $(document).on('click', '.date-popup .date-day, .date-popup .date-today', function () {
        var iso   = $(this).hasClass('date-today') ? isoDate(new Date()) : $(this).data('date');
        var input = dateTarget;

        if (input.getAttribute('data-kind') === 'datetime') {
            var time = (input.value.split(/[ T]+/)[1] || '09:00').slice(0, 5);

            input.value = iso + ' ' + time;
        } else {
            input.value = iso;
        }

        input.setCustomValidity('');
        closeDatePopup();
        $(input).trigger('input').trigger('change').trigger('focus');
    });

    $(document).on('click', function () {
        closeDatePopup();
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && $datePopup) {
            e.preventDefault();
            closeDatePopup();
        }
    });

    $(window).on('resize', closeDatePopup);


    // ------------------------------------------------------------------
    // Bakgrundsjobb via sidvisningar (när cron inte kör). Servern avgör
    // om det är dags; anropet körs i bakgrunden och sidan väntar inte.
    // Sidor som står öppna länge frågar igen varje minut när de syns.
    // ------------------------------------------------------------------
    var jobsMode = $('#app-script').data('jobs');

    function triggerJobs() {
        if (document.hidden) {
            return;
        }

        $.ajax({ url: baseUrl + '/jobs.php', method: 'POST', global: false }).fail(function () {
            // Ingen åtgärd: nästa sidvisning försöker igen
        });
    }

    if (jobsMode === 'due') {
        setTimeout(triggerJobs, 1500);
    }

    if (jobsMode === 'due' || jobsMode === 'on') {
        setInterval(triggerJobs, 60000);
    }

})(jQuery);
