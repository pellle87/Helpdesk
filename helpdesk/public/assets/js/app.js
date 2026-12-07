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
    function api(action, data) {
        return $.ajax({
            url: baseUrl + '/api.php?action=' + encodeURIComponent(action),
            method: 'POST',
            data: data,
            dataType: 'json'
        }).fail(function (xhr) {
            var message = (xhr.responseJSON && xhr.responseJSON.error) || t('Något gick fel. Försök igen.');
            alert(message);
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

    // Bekräftelse före formulär skickas
    $(document).on('submit', 'form.confirm', function (e) {
        if (!window.confirm($(this).data('confirm') || t('Är du säker?'))) {
            e.preventDefault();
        }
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

    // Tema: auto -> ljust -> mörkt -> auto
    $('.theme-toggle').on('click', function () {
        var $btn  = $(this);
        var order = ['auto', 'light', 'dark'];
        var next  = order[(order.indexOf($btn.attr('data-theme')) + 1) % order.length];

        var labels = { auto: t('Tema: följ systemet'), light: t('Tema: ljust'), dark: t('Tema: mörkt') };

        $('html').attr('data-theme', next);
        $btn.attr('data-theme', next);
        $btn.find('.theme-label').text(labels[next]);

        api('set_theme', { theme: next });
    });

    // Bildvisare för miniatyrer
    $(document).on('click', 'a.lightbox', function (e) {
        e.preventDefault();

        var $overlay = $('<div class="lightbox-overlay"></div>')
            .append($('<img>').attr('src', $(this).attr('href')))
            .appendTo('body');

        $overlay.on('click', function () {
            $overlay.remove();
        });
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape') {
            $('.lightbox-overlay').remove();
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
            window.location.reload();
        }).fail(function (xhr) {
            alert((xhr.responseJSON && xhr.responseJSON.error) || t('Kunde inte spara kommentaren.'));
            $button.prop('disabled', false).text(t('Skicka'));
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

    function openResolveDialog(status) {
        if (!resolveDialog) {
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
        delete resolveDialog.dataset.saved;
    });

    $('#resolve-form').on('submit', function (e) {
        e.preventDefault();

        var $form  = $(this);
        var isUser = $form.find('select[name="resolution_code"]').length === 0;
        var action = isUser ? 'resolve_own' : 'resolve';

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

    // Svar som samtidigt löser/stänger: visa val av orsak
    $('#reply-status').on('change', function () {
        var resolving = ['resolved', 'closed'].indexOf($(this).val()) !== -1;

        $('.reply-resolution').prop('hidden', !resolving);
        $('#reply-resolution-code').prop('required', resolving);

        if (resolving) {
            $('#comment-form input[name="internal"]').prop('checked', false);
        }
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
        if (!window.confirm(t('Ta bort deltagaren från ärendet?'))) {
            return;
        }

        api('remove_participant', {
            ticket_id: ticketId,
            user_id: $(this).data('user')
        }).done(function () {
            window.location.reload();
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
                $('<li></li>')
                    .html(highlight(option, term))
                    .data('value', option)
                    .toggleClass('selected', option.toLowerCase() === current)
                    .appendTo($list);
            });

            var exact = options.some(function (option) {
                return option.toLowerCase() === lower;
            });

            if (term !== '' && !exact) {
                $('<li class="ac-create"></li>')
                    .html('+ Ny: <strong>' + escapeHtml(term) + '</strong>')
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
                alert((xhr.responseJSON && xhr.responseJSON.error) || t('Bilden kunde inte laddas upp.'));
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
            if (!ids.length || !window.confirm(question)) {
                return;
            }

            api('kb_image_delete', { ids: ids }).done(function () {
                images = images.filter(function (image) {
                    return ids.indexOf(image.id) === -1;
                });
                render();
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
                    alert((xhr.responseJSON && xhr.responseJSON.error) || t('Bilden kunde inte laddas upp.'));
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
                alert('Gruppen finns redan i listan.');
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
                alert('Klistra in gruppens Object ID (ett GUID), eller sök på namnet och välj i listan.');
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
        alert((xhr && xhr.responseJSON && xhr.responseJSON.error) || t('Passkey-åtgärden misslyckades.'));
    }

    var passkeysSupported = !!(window.PublicKeyCredential && navigator.credentials);

    // Logga in med passkey
    $('#passkey-login').on('click', function () {
        if (!passkeysSupported) {
            alert('Din webbläsare stöder inte passkeys.');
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
            alert('Din webbläsare stöder inte passkeys.');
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
                    alert('Webbläsaren är för gammal för passkeys. Uppdatera och försök igen.');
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
    // @-taggning i textfält (nytt ärende och kommentarer).
    // Skriv @ och början av ett namn, välj med pil/Enter eller klick.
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

    $('textarea.mention-input').each(function () {
        var textarea = this;
        var $form    = $(textarea).closest('form');
        var $list    = $('<ul class="mention-list" role="listbox" hidden></ul>');
        var users    = [];
        var active   = 0;
        var query    = null;
        var request  = null;
        var timer    = null;

        $(textarea).after($list);
        $(textarea).parent().addClass('mention-wrap');

        // Texten mellan @ och markören, eller null om man inte håller på att tagga
        function currentQuery() {
            var before = textarea.value.slice(0, textarea.selectionStart);
            var match  = before.match(/(^|[\s(])@([^\s@]{0,30}(?: [^\s@]{0,30})?)$/);

            return match ? match[2] : null;
        }

        function close() {
            $list.prop('hidden', true).empty();
            users = [];
            query = null;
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
            placeList();
        }

        // Lägg listan på raden under markören, och ovanför om den inte får plats nedanför
        function placeList() {
            var caret     = caretCoordinates(textarea, textarea.selectionStart);
            var top       = textarea.offsetTop + caret.top + caret.height + 4;
            var left      = textarea.offsetLeft + caret.left;
            var maxLeft   = textarea.offsetLeft + textarea.offsetWidth - $list.outerWidth();
            var rect      = textarea.getBoundingClientRect();
            var below     = rect.top + caret.top + caret.height + $list.outerHeight() + 8;

            if (below > window.innerHeight && rect.top + caret.top - $list.outerHeight() > 0) {
                top = textarea.offsetTop + caret.top - $list.outerHeight() - 4;
            }

            $list.css({
                top: Math.max(0, top),
                left: Math.max(textarea.offsetLeft, Math.min(left, maxLeft))
            });
        }

        function search() {
            var q = currentQuery();

            if (q === null) {
                close();
                return;
            }

            query = q;

            if (request) {
                request.abort();
            }

            var internal = $form.find('input[name=internal]').is(':checked') ? 1 : 0;

            request = $.getJSON(baseUrl + '/api.php', { action: 'mention_users', q: q, internal: internal })
                .done(function (res) {
                    users  = res.users || [];
                    active = 0;
                    render();
                });
        }

        function choose(user) {
            var caret  = textarea.selectionStart;
            var before = textarea.value.slice(0, caret);
            var after  = textarea.value.slice(caret);
            var start  = before.lastIndexOf('@');
            var insert = '@' + user.name + ' ';

            textarea.value = before.slice(0, start) + insert + after;
            textarea.selectionStart = textarea.selectionEnd = start + insert.length;

            if (!$form.find('input[name="mentions[]"][value="' + user.id + '"]').length) {
                $form.append($('<input type="hidden" name="mentions[]">').val(user.id));
            }

            close();
            textarea.focus();
        }

        $(textarea).on('input click', function () {
            clearTimeout(timer);
            timer = setTimeout(search, 150);
        });

        $(textarea).on('keydown', function (e) {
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

        // mousedown i stället för click så att textfältet inte hinner tappa fokus
        $list.on('mousedown', '.mention-item', function (e) {
            e.preventDefault();
            choose(users[Number($(this).data('index'))]);
        });

        $(textarea).on('blur', function () {
            setTimeout(close, 150);
        });
    });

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

            if (!$(this).hasClass('unread')) {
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
                $list.find('.notif-item').removeClass('unread');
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

        setInterval(function () {
            if (document.hidden) {
                return;
            }

            $.getJSON(baseUrl + '/api.php', { action: 'notification_count' }).done(function (res) {
                setCount(res.unread);
            });
        }, 60000);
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

    // Knappar med data-confirm frågar innan formuläret skickas
    $(document).on('click', 'button[data-confirm]', function (e) {
        if (!window.confirm($(this).data('confirm'))) {
            e.preventDefault();
        }
    });

})(jQuery);
