// Small page helpers. Every page works without this file.
(function () {
	"use strict";

	// A picture that fails to load is hidden instead of showing a broken icon.
	document.addEventListener(
		"error",
		function (ev) {
			var el = ev.target;
			if (el && el.tagName === "IMG") el.style.visibility = "hidden";
		},
		true,
	);

	// Character portraits: each click turns the character a quarter turn.
	document.querySelectorAll(".js-turn").forEach(function (button) {
		var imgs = button.querySelectorAll("img");
		var at = 0;
		button.addEventListener("click", function () {
			imgs[at].hidden = true;
			at = (at + 1) % imgs.length;
			imgs[at].hidden = false;
		});
	});

	// Copy link.
	document.querySelectorAll(".js-share").forEach(function (button) {
		if (!navigator.clipboard) return;
		button.hidden = false;
		var label = button.textContent;
		button.addEventListener("click", function () {
			var url = location.origin + location.pathname;
			navigator.clipboard.writeText(url).then(function () {
				button.textContent = button.getAttribute("data-done");
				setTimeout(function () {
					button.textContent = label;
				}, 1800);
			});
		});
	});

	// Award filters.
	document.querySelectorAll(".js-filters").forEach(function (form) {
		var sheet = form.closest(".sheet");
		var rows = sheet.querySelectorAll(".js-awards tbody tr");
		var count = form.querySelector(".filter-count");
		var none = sheet.querySelector(".js-none");
		var selects = form.querySelectorAll("select");
		form.hidden = false;
		function apply() {
			var shown = 0;
			rows.forEach(function (row) {
				var ok = true;
				selects.forEach(function (sel) {
					if (sel.value && row.getAttribute("data-" + sel.getAttribute("data-filter")) !== sel.value) ok = false;
				});
				row.hidden = !ok;
				if (ok) shown++;
			});
			count.textContent = shown === rows.length ? "" : "Showing " + shown + " of " + rows.length;
			none.hidden = shown > 0;
		}
		form.addEventListener("change", apply);
		form.addEventListener("submit", function (ev) {
			ev.preventDefault();
		});
	});

	// Section tabs: mark the section in view.
	document.querySelectorAll(".js-tabs").forEach(function (nav) {
		if (!("IntersectionObserver" in window)) return;
		var links = {};
		nav.querySelectorAll("a").forEach(function (a) {
			links[a.getAttribute("href").slice(1)] = a;
		});
		var visible = {};
		var observer = new IntersectionObserver(
			function (entries) {
				entries.forEach(function (en) {
					visible[en.target.id] = en.isIntersecting;
				});
				var current = null;
				Object.keys(links).forEach(function (id) {
					if (!current && visible[id]) current = id;
				});
				Object.keys(links).forEach(function (id) {
					links[id].classList.toggle("on", id === current);
				});
				if (current && nav.scrollWidth > nav.clientWidth) {
					var a = links[current];
					nav.scrollTo({ left: a.offsetLeft - nav.clientWidth / 2 + a.clientWidth / 2 });
				}
			},
			{ rootMargin: "-70px 0px -55% 0px" },
		);
		Object.keys(links).forEach(function (id) {
			var el = document.getElementById(id);
			if (el) observer.observe(el);
		});
	});

	// Directory: filter the list while typing.
	var find = document.querySelector(".js-find");
	var roster = document.querySelector(".js-roster");
	if (find && roster) {
		var items = roster.querySelectorAll("li");
		var total = document.querySelector(".js-find-count");
		var noMatch = document.querySelector(".js-find-none");
		var filter = function () {
			var q = find.value.trim().toLowerCase().replace(/\s+/g, "");
			var shown = 0;
			items.forEach(function (li) {
				var ok = !q || li.getAttribute("data-name").indexOf(q) !== -1;
				li.hidden = !ok;
				if (ok) shown++;
			});
			if (total) total.textContent = shown;
			if (noMatch) noMatch.hidden = shown > 0 || !items.length;
		};
		find.addEventListener("input", filter);
	}
})();
