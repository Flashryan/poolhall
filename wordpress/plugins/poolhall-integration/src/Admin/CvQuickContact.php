<?php
/**
 * CV quick contact: drop CVs, get one-tap WhatsApp messages.
 *
 * @package Poolhall\Integration
 */

declare(strict_types=1);

namespace Poolhall\Integration\Admin;

/**
 * Candidates → Quick contact.
 *
 * The recruiter drops a pile of job-board CVs onto the page; each is read
 * in the browser (pdf.js / mammoth), and a row appears with the name, phone
 * and a pre-written message. The WhatsApp button opens the recruiter's own
 * WhatsApp with that text ready, so he still presses send himself.
 *
 * CVs never leave the recruiter's computer: nothing is uploaded or stored.
 */
final class CvQuickContact {

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 21 );
	}

	public function menu(): void {
		add_submenu_page( 'poolhall-candidates', 'Quick contact', 'Quick contact', 'manage_options', 'poolhall-quick-contact', array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
<div class="wrap">
<h1>Quick contact</h1>
<p style="max-width:70ch">Drop CVs from job-board applications below. Each one gets a ready-written WhatsApp message: press the button, check it, send. CVs are read on this computer only and are never uploaded.</p>
<p><label>Role <input id="qc-role" class="regular-text" placeholder="e.g. Site Manager"></label></p>
<p><label>Message<br><textarea id="qc-msg" rows="3" class="large-text">Hi {name}, thanks for applying for the {role} role with Poolhall Recruitment. Are you free for a quick chat this week? Matthew</textarea></label><br><span class="description">{name} and {role} are filled in for each candidate.</span></p>
<div id="qc-drop" style="border:2px dashed #8c8f94;padding:32px;text-align:center;background:#fff;cursor:pointer">Drop CVs here (PDF or Word), or click to choose<input id="qc-file" type="file" multiple accept=".pdf,.docx" hidden></div>
<table class="widefat striped" style="margin-top:16px"><thead><tr><th>CV</th><th>Name</th><th>Phone</th><th>Email</th><th></th></tr></thead><tbody id="qc-rows"></tbody></table>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/mammoth/1.6.0/mammoth.browser.min.js"></script>
<script>
(function () {
	pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
	var $ = function (id) { return document.getElementById(id); };
	var msg = $('qc-msg'), role = $('qc-role');
	try { msg.value = localStorage.getItem('qcMsg') || msg.value; role.value = localStorage.getItem('qcRole') || ''; } catch (e) {}

	function text(file) {
		return file.arrayBuffer().then(function (buf) {
			if (/\.docx$/i.test(file.name)) { return mammoth.extractRawText({ arrayBuffer: buf }).then(function (r) { return r.value; }); }
			return pdfjsLib.getDocument({ data: buf }).promise.then(function (pdf) {
				var jobs = [];
				for (var i = 1; i <= Math.min(pdf.numPages, 3); i++) {
					jobs.push(pdf.getPage(i).then(function (p) { return p.getTextContent(); }).then(function (c) { return c.items.map(function (x) { return x.str; }).join('\n'); }));
				}
				return Promise.all(jobs).then(function (t) { return t.join('\n'); });
			});
		});
	}

	function intl(raw) {
		var p = raw.replace(/\(0\)/g, ''), plus = /^\s*\+/.test(p), d = p.replace(/\D/g, '');
		if (!plus && d.indexOf('00') === 0) { d = d.slice(2); } else if (!plus && d.charAt(0) === '0') { d = '44' + d.slice(1); }
		return d.length >= 10 && d.length <= 15 ? d : '';
	}

	function parse(t, fname) {
		var email = (t.match(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i) || [''])[0];
		var phones = t.match(/(\+44\s?\(?0?\)?\s?7\d{3}|\(?07\d{3}\)?)[\s-]?\d{3}[\s-]?\d{3}|\+?\d[\d\s-]{9,15}\d/g) || [];
		var phone = phones.find(function (p) { return /^(\+?44|0)\s?\(?0?\)?\s?7/.test(p.replace(/\s/g, '')); }) || phones[0] || '';
		var line = t.split('\n').map(function (s) { return s.trim(); }).find(function (s) { return /^[A-Za-z][A-Za-z' -]{2,40}$/.test(s) && !/curriculum|vitae|resume|profile|cv\b/i.test(s); });
		var name = line || fname.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').replace(/\b(cv|resume|curriculum vitae)\b/ig, '').trim();
		return { name: name, phone: phone.trim(), email: email };
	}

	function link(tr) {
		var n = tr.querySelector('.qc-n').value.trim().split(/\s+/)[0] || 'there';
		var num = intl(tr.querySelector('.qc-p').value);
		var body = msg.value.replace(/\{name\}/g, n).replace(/\{role\}/g, role.value.trim() || 'advertised');
		var a = tr.querySelector('a');
		a.href = num ? 'https://wa.me/' + num + '?text=' + encodeURIComponent(body) : '#';
		a.style.opacity = num ? 1 : 0.4;
		a.textContent = num ? 'WhatsApp' : 'No mobile found';
	}

	function relinkAll() {
		try { localStorage.setItem('qcMsg', msg.value); localStorage.setItem('qcRole', role.value); } catch (e) {}
		document.querySelectorAll('#qc-rows tr').forEach(link);
	}

	function add(file) {
		var tr = document.createElement('tr');
		tr.innerHTML = '<td></td><td><input class="qc-n"></td><td><input class="qc-p"></td><td class="qc-e"></td><td><a class="button button-primary" target="_blank" rel="noopener">Reading…</a></td>';
		tr.cells[0].textContent = file.name;
		$('qc-rows').appendChild(tr);
		tr.querySelector('a').addEventListener('click', function () { tr.style.opacity = 0.5; });
		tr.querySelectorAll('input').forEach(function (i) { i.addEventListener('input', function () { link(tr); }); });
		text(file).then(function (t) { return parse(t, file.name); }, function () { return parse('', file.name); }).then(function (c) {
			tr.querySelector('.qc-n').value = c.name; tr.querySelector('.qc-p').value = c.phone; tr.querySelector('.qc-e').textContent = c.email; link(tr);
		});
	}

	function take(files) { Array.prototype.forEach.call(files, function (f) { if (/\.(pdf|docx)$/i.test(f.name)) { add(f); } }); }
	var drop = $('qc-drop');
	drop.addEventListener('click', function () { $('qc-file').click(); });
	$('qc-file').addEventListener('change', function (e) { take(e.target.files); e.target.value = ''; });
	drop.addEventListener('dragover', function (e) { e.preventDefault(); drop.style.background = '#f0f6fc'; });
	drop.addEventListener('dragleave', function () { drop.style.background = '#fff'; });
	drop.addEventListener('drop', function (e) { e.preventDefault(); drop.style.background = '#fff'; take(e.dataTransfer.files); });
	msg.addEventListener('input', relinkAll);
	role.addEventListener('input', relinkAll);
}());
</script>
		<?php
	}
}
