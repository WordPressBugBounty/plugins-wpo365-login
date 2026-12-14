/**
 * WPO365 Mail Log page: the Info dialog, the Delete log confirmation and, without a premium plugin, the dialog that
 * the premium controls open instead (search, date range, sorting, bulk action, preview).
 */
;(function () {
  var page = document.getElementById('wpo365-mail-log')

  if (!page) {
    return
  }

  var dialog = document.getElementById('wpo365-mail-log-dialog')
  var premium = page.getAttribute('data-premium') === '1'
  var preview = page.getAttribute('data-preview') === '1'

  // Clicking or operating these opens the premium dialog.
  var teaserClickSelector = [
    '[data-wpo365-premium]',
    '.search-box input[type=submit]',
    'th.sortable a',
    'th.sorted a',
    '#doaction',
    '#doaction2',
    '.check-column input[type=checkbox]',
  ].join(',')
  var teaserInputSelector = ['[data-wpo365-premium]', '.search-box input[type=search]', '.bulkactions select'].join(',')

  function closest(element, selector) {
    while (element && element.nodeType === 1) {
      if (element.matches ? element.matches(selector) : element.msMatchesSelector(selector)) {
        return element
      }

      element = element.parentElement
    }

    return null
  }

  function openDialog(template) {
    // A mousedown that opened the dialog is followed by a click.
    if (!dialog || !template || dialog.open) {
      return
    }

    var body = dialog.querySelector('.wpo365-mail-log-dialog-body')
    body.innerHTML = ''
    body.appendChild(document.importNode(template.content, true))

    if (typeof dialog.showModal === 'function') {
      dialog.showModal()
    } else {
      window.alert(body.textContent.replace(/\s+/g, ' ').trim())
    }
  }

  function openTeaser(event) {
    event.preventDefault()
    event.stopPropagation()

    if (event.target && typeof event.target.blur === 'function') {
      event.target.blur()
    }

    openDialog(document.getElementById('wpo365-mail-log-teaser'))
  }

  page.addEventListener(
    'click',
    function (event) {
      var info = closest(event.target, '.wpo365-mail-info')

      if (info) {
        event.preventDefault()
        openDialog(document.getElementById('wpo365-mail-info-' + info.getAttribute('data-id')))
        return
      }

      var confirmButton = closest(event.target, '[data-wpo365-confirm]')

      if (confirmButton && !window.confirm(confirmButton.getAttribute('data-wpo365-confirm'))) {
        event.preventDefault()
        return
      }

      // The premium preview app handles these clicks itself.
      if (!preview && closest(event.target, '.wpo365-mail-preview')) {
        openTeaser(event)
        return
      }

      if (!premium && closest(event.target, teaserClickSelector)) {
        openTeaser(event)
      }
    },
    true
  )

  if (premium) {
    return
  }

  page.addEventListener(
    'mousedown',
    function (event) {
      if (closest(event.target, teaserInputSelector)) {
        openTeaser(event)
      }
    },
    true
  )

  page.addEventListener(
    'keydown',
    function (event) {
      var ignored = ['Tab', 'Shift', 'Escape', 'Alt', 'Control', 'Meta']

      if (ignored.indexOf(event.key) === -1 && closest(event.target, teaserInputSelector)) {
        openTeaser(event)
      }
    },
    true
  )
})()
