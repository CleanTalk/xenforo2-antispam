/**
 * Bulk actions for the moderator approval queue.
 *
 * XenForo's queue already posts a queue[contentType][contentId] = action map to
 * approval-queue/process; this only adds per-item selection and a single action
 * picker that fills in those existing radio buttons.
 */
(function () {
	'use strict'

	if (document.documentElement.getAttribute('data-template') !== 'approval_queue') {
		return
	}

	var form = document.querySelector('form.approvalQueue')
	if (!form) {
		return
	}

	var items = Array.prototype.slice.call(form.querySelectorAll('.js-approvalQueue-item'))
	if (!items.length) {
		return
	}

	var ACTIONS = [
		{ value: 'approve', label: 'Approve' },
		{ value: 'rejectOrDelete', label: 'Reject / delete' },
		{ value: 'spam_clean', label: 'Spam clean (block)' },
		{ value: '', label: 'Do nothing' }
	]

	function pickRadio(radios, action) {
		if (action === 'rejectOrDelete') {
			var reject = radios.filter(function (r) { return r.value === 'reject' })[0]
			if (reject) {
				return reject
			}
			return radios.filter(function (r) { return r.value === 'delete' })[0] || null
		}

		return radios.filter(function (r) { return r.value === action })[0] || null
	}

	function setDoNothing(entry) {
		var radio = pickRadio(entry.radios, '')
		if (radio) {
			radio.checked = true
			radio.dispatchEvent(new Event('change', { bubbles: true }))
			return
		}

		entry.radios.forEach(function (r) { r.checked = false })
	}

	var entries = items.map(function (item) {
		var radios = Array.prototype.slice.call(
			item.querySelectorAll('input[type="radio"][name^="queue["]')
		)
		if (!radios.length) {
			return null
		}

		var box = document.createElement('input')
		box.type = 'checkbox'
		box.className = 'yht-aq-select'
		box.setAttribute('aria-label', 'Select this item')

		var wrap = document.createElement('label')
		wrap.className = 'yht-aq-selectWrap'
		wrap.appendChild(box)
		wrap.appendChild(document.createTextNode(' Select'))

		var body = item.querySelector('.block-body') || item
		body.insertBefore(wrap, body.firstChild)

		return { item: item, radios: radios, box: box }
	}).filter(Boolean)

	var bar = document.createElement('div')
	bar.className = 'yht-aq-bar'

	var allLabel = document.createElement('label')
	allLabel.className = 'yht-aq-all'

	var allBox = document.createElement('input')
	allBox.type = 'checkbox'
	allBox.className = 'yht-aq-allBox'
	allLabel.appendChild(allBox)
	allLabel.appendChild(document.createTextNode(' Select all'))

	var count = document.createElement('span')
	count.className = 'yht-aq-count'

	var select = document.createElement('select')
	select.className = 'input yht-aq-action'
	ACTIONS.forEach(function (action) {
		var opt = document.createElement('option')
		opt.value = action.value
		opt.textContent = action.label
		select.appendChild(opt)
	})

	var apply = document.createElement('button')
	apply.type = 'button'
	apply.className = 'button button--primary yht-aq-apply'
	apply.textContent = 'Apply to selected'

	bar.appendChild(allLabel)
	bar.appendChild(count)
	bar.appendChild(select)
	bar.appendChild(apply)
	form.insertBefore(bar, form.firstChild)

	function refresh() {
		var selected = entries.filter(function (e) { return e.box.checked }).length
		count.textContent = selected + ' selected'
		allBox.checked = selected === entries.length && selected > 0
		allBox.indeterminate = selected > 0 && selected < entries.length
	}

	entries.forEach(function (e) {
		e.box.addEventListener('change', refresh)
	})

	allBox.addEventListener('change', function () {
		entries.forEach(function (e) { e.box.checked = allBox.checked })
		refresh()
	})

	apply.addEventListener('click', function () {
		var action = select.value
		var applied = 0
		var skipped = 0
		var plan = []

		entries.forEach(function (e) {
			var radio = e.box.checked ? pickRadio(e.radios, action) : null

			if (e.box.checked && radio) {
				applied++
			} else {
				// Unselected rows and selected rows that do not offer the
				// chosen action must not submit a previously selected action.
				if (e.box.checked) {
					skipped++
				}
				radio = null
			}

			plan.push({ entry: e, radio: radio })
		})

		if (!applied) {
			window.alert('None of the selected items support that action.')
			return
		}

		plan.forEach(function (p) {
			if (p.radio) {
				p.radio.checked = true
				p.radio.dispatchEvent(new Event('change', { bubbles: true }))
			} else {
				setDoNothing(p.entry)
			}
		})

		if (skipped) {
			window.alert(
				applied + ' item(s) will be processed; ' + skipped +
				' item(s) do not offer that action and will not be processed.'
			)
		}

		var submit = form.querySelector(
			'.formSubmitRow button[type="submit"], button[type="submit"]'
		)
		if (submit) {
			submit.click()
		} else if (typeof form.requestSubmit === 'function') {
			form.requestSubmit()
		}
	})

	var style = document.createElement('style')
	style.textContent = [
		'.yht-aq-bar{display:flex;flex-wrap:wrap;align-items:center;gap:10px;',
		'padding:10px 12px;margin:0 0 12px;border:1px solid rgba(127,127,127,.35);',
		'border-radius:8px;background:rgba(127,127,127,.06)}',
		'.yht-aq-bar .input{max-width:220px;margin:0}',
		'.yht-aq-all,.yht-aq-selectWrap{display:inline-flex;align-items:center;gap:6px;',
		'font-weight:600;margin:0}',
		'.yht-aq-selectWrap{margin:0 0 8px;font-weight:400}',
		'.yht-aq-count{color:rgba(127,127,127,1);font-size:13px}'
	].join('')
	document.head.appendChild(style)

	refresh()
})()
