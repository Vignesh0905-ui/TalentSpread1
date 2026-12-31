
// TalentSpread Production Portal
document.addEventListener("DOMContentLoaded", () => {

    // 1. Portal Navigation
    const sectionIds = ["home", "search", "openings", "applications", "profiles"];

    const sections = sectionIds
        .map(id => document.getElementById(id))
        .filter(Boolean);

    const navLinks = document.querySelectorAll(
        "[data-prod-nav][href^='#']"
    );

    function showSection() {
        let activeId = window.location.hash.slice(1);

        if (!sectionIds.includes(activeId)) {
            activeId = "home";
        }

        sections.forEach(section => {
            section.hidden = section.id !== activeId;
        });

        navLinks.forEach(link => {
            const isActive =
                link.getAttribute("href") === `#${activeId}`;

            link.classList.toggle("active", isActive);

            if (isActive) {
                link.setAttribute("aria-current", "page");
            } else {
                link.removeAttribute("aria-current");
            }
        });

        window.scrollTo({ top: 0, behavior: "auto" });
    }

    showSection();
    window.addEventListener("hashchange", showSection);

    // Simple sidebar hover expand/collapse (works alongside CSS :hover)
    const prodSidebar = document.querySelector("aside.portal-sidebar");
    if (prodSidebar) {
        prodSidebar.addEventListener("mouseenter", () => {
            prodSidebar.classList.add("is-expanded");
        });
        prodSidebar.addEventListener("mouseleave", () => {
            prodSidebar.classList.remove("is-expanded");
        });
    }


    // 2. Mouse-Following Red Spotlight
    const cards = document.querySelectorAll(".card");

    cards.forEach(card => {

        card.addEventListener("pointermove", event => {
            const rect = card.getBoundingClientRect();

            const x = event.clientX - rect.left;
            const y = event.clientY - rect.top;

            card.style.setProperty("--mx", `${x}px`);
            card.style.setProperty("--my", `${y}px`);
        });

        card.addEventListener("pointerleave", () => {
            card.style.setProperty("--mx", "50%");
            card.style.setProperty("--my", "50%");
        });

    });

    // 3. My Openings client-side search & status filter
    const openingSearch = document.getElementById("openingSearch");
    const openingStatusFilter = document.getElementById("openingStatusFilter");
    const openingItems = document.querySelectorAll(".opening-card-item");
    const openingsEmptyFilter = document.getElementById("openingsEmptyFilter");

    if ((openingSearch || openingStatusFilter) && openingItems.length > 0) {
        const applyOpeningFilter = () => {
            const term = openingSearch ? openingSearch.value.trim().toLowerCase() : "";
            const status = openingStatusFilter ? openingStatusFilter.value : "all";
            let visible = 0;

            openingItems.forEach(item => {
                const matchesStatus = status === "all" || item.dataset.openingStatus === status;
                const haystack = item.dataset.openingSearch || "";
                const matchesTerm = term === "" || haystack.includes(term);
                const show = matchesStatus && matchesTerm;
                item.hidden = !show;
                if (show) visible++;
            });

            if (openingsEmptyFilter) {
                openingsEmptyFilter.hidden = visible > 0;
            }
        };

        if (openingSearch) openingSearch.addEventListener("input", applyOpeningFilter);
        if (openingStatusFilter) openingStatusFilter.addEventListener("change", applyOpeningFilter);
    }

    // 3B. My Openings — Delete Confirmation Modal (mandatory acknowledgment & duplicate-submit lock)
    const deleteOpeningModal = document.getElementById("deleteOpeningModal");
    const deleteOpeningForm = document.getElementById("deleteOpeningForm");
    const deleteOpeningIdInput = document.getElementById("deleteOpeningIdInput");
    const deleteOpeningPrompt = document.getElementById("deleteOpeningPrompt");
    const deleteOpeningHint = document.getElementById("deleteOpeningHint");
    const deleteOpeningImpactAlert = document.getElementById("deleteOpeningImpactAlert");
    const deleteOpeningAckCheck = document.getElementById("deleteOpeningAckCheck");
    const deleteOpeningAckLabel = document.getElementById("deleteOpeningAckLabel");
    const deleteOpeningConfirmBtn = document.getElementById("deleteOpeningConfirmBtn");
    let deleteOpeningSubmitting = false;

    if (deleteOpeningModal && deleteOpeningForm && deleteOpeningIdInput && deleteOpeningAckCheck && deleteOpeningConfirmBtn) {
        const syncDeleteConfirmState = () => {
            deleteOpeningConfirmBtn.disabled = deleteOpeningSubmitting || !deleteOpeningAckCheck.checked || !deleteOpeningIdInput.value;
        };

        deleteOpeningAckCheck.addEventListener("change", syncDeleteConfirmState);

        deleteOpeningModal.addEventListener("show.bs.modal", event => {
            const trigger = event.relatedTarget;
            if (!trigger) return;
            const id = (trigger.getAttribute("data-opening-id") || "").trim();
            const title = (trigger.getAttribute("data-opening-title") || "this opening").trim();
            const appCount = Math.max(0, parseInt(trigger.getAttribute("data-opening-apps") || "0", 10) || 0);

            deleteOpeningSubmitting = false;
            deleteOpeningIdInput.value = id;
            deleteOpeningAckCheck.checked = false;
            deleteOpeningConfirmBtn.textContent = "Delete Permanently";

            if (deleteOpeningPrompt) {
                deleteOpeningPrompt.textContent = "";
                deleteOpeningPrompt.appendChild(document.createTextNode('Are you sure you want to permanently delete "'));
                const strong = document.createElement("strong");
                strong.textContent = title;
                deleteOpeningPrompt.appendChild(strong);
                deleteOpeningPrompt.appendChild(document.createTextNode('"?'));
            }

            if (appCount > 0) {
                const noun = appCount === 1 ? "application" : "applications";
                if (deleteOpeningHint) deleteOpeningHint.hidden = true;
                const impactPhrase = appCount === 1
                    ? "that application, its status history, and its application attachment links"
                    : `those ${appCount} applications, their status history, and their application attachment links`;
                if (deleteOpeningImpactAlert) {
                    deleteOpeningImpactAlert.textContent = `This opening has ${appCount} associated ${noun}. Permanently deleting it will remove ${impactPhrase} from this opening. Applicant user accounts, talent profiles, portfolio records, and uploaded files will NOT be deleted. This action cannot be undone.`;
                    deleteOpeningImpactAlert.hidden = false;
                }
                if (deleteOpeningAckLabel) {
                    deleteOpeningAckLabel.textContent = "I understand that this opening and its associated applications will be permanently deleted.";
                }
            } else {
                if (deleteOpeningHint) deleteOpeningHint.hidden = false;
                if (deleteOpeningImpactAlert) {
                    deleteOpeningImpactAlert.textContent = "";
                    deleteOpeningImpactAlert.hidden = true;
                }
                if (deleteOpeningAckLabel) {
                    deleteOpeningAckLabel.textContent = "I understand that this opening will be permanently deleted and cannot be recovered.";
                }
            }

            syncDeleteConfirmState();
        });

        deleteOpeningModal.addEventListener("hidden.bs.modal", () => {
            deleteOpeningSubmitting = false;
            deleteOpeningAckCheck.checked = false;
            deleteOpeningConfirmBtn.textContent = "Delete Permanently";
            syncDeleteConfirmState();
        });

        deleteOpeningForm.addEventListener("submit", event => {
            if (deleteOpeningSubmitting || !deleteOpeningAckCheck.checked || !deleteOpeningIdInput.value) {
                event.preventDefault();
                return;
            }
            deleteOpeningSubmitting = true;
            deleteOpeningConfirmBtn.disabled = true;
            deleteOpeningConfirmBtn.textContent = "Deleting...";
        });
    }

    // 4. Production Profiles detail modal (shared read-only modal for #profiles and #search)
    const houseModal = document.getElementById("houseProfileModal");
    const populateHouseModal = (info) => {
        const setText = (id, value) => {
            const el = document.getElementById(id);
            if (el) el.textContent = value || "";
        };

        setText("houseProfileModalTitle", info.name);
        setText("houseProfileModalLocation", info.location);
        setText("houseProfileModalDesc", info.description);
        setText("houseProfileModalOpenings", info.openings_label);
        setText("houseProfileModalRegistered", info.registered_label);

        const logoWrap = document.getElementById("houseProfileModalLogo");
        if (logoWrap) {
            const logoUrl = (info.logo_url || "").trim();
            const initials = info.initials || "TS";
            logoWrap.innerHTML = "";
            if (/^(https?:\/\/|\.\.\/uploads\/)/i.test(logoUrl)) {
                const img = document.createElement("img");
                img.src = logoUrl;
                img.alt = (info.name || "Production House") + " logo";
                img.addEventListener("error", () => {
                    logoWrap.innerHTML = "";
                    const span = document.createElement("span");
                    span.className = "fw-semibold text-secondary small";
                    span.textContent = initials;
                    logoWrap.appendChild(span);
                }, { once: true });
                logoWrap.appendChild(img);
            } else {
                const span = document.createElement("span");
                span.className = "fw-semibold text-secondary small";
                span.textContent = initials;
                logoWrap.appendChild(span);
            }
        }

        const websiteWrap = document.getElementById("houseProfileModalWebsiteWrap");
        const websiteLink = document.getElementById("houseProfileModalWebsite");
        const website = info.website_url || "";
        if (websiteWrap && websiteLink) {
            if (/^https?:\/\//i.test(website)) {
                websiteLink.setAttribute("href", website);
                websiteWrap.hidden = false;
            } else {
                websiteLink.setAttribute("href", "#");
                websiteWrap.hidden = true;
            }
        }

        const opWrap = document.getElementById("houseProfileModalOpeningsListWrap");
        const opList = document.getElementById("houseProfileModalOpeningsList");
        if (opWrap && opList) {
            opList.innerHTML = "";
            if (Array.isArray(info.openings) && info.openings.length > 0) {
                info.openings.forEach(op => {
                    const row = document.createElement("div");
                    row.className = "border-top pt-2 ts-modal-opening-row";
                    const title = document.createElement("div");
                    title.className = "fw-semibold small";
                    title.textContent = op.title || "Opening";
                    const meta = document.createElement("div");
                    meta.className = "small text-secondary";
                    const parts = [op.category, op.location, op.budget, op.positions ? `${op.positions} needed` : ""].filter(Boolean);
                    meta.textContent = parts.join(" · ");
                    row.appendChild(title);
                    row.appendChild(meta);
                    opList.appendChild(row);
                });
                opWrap.hidden = false;
            } else {
                opWrap.hidden = true;
            }
        }
    };

    if (houseModal) {
        houseModal.addEventListener("show.bs.modal", event => {
            const trigger = event.relatedTarget;
            if (!trigger) return;
            populateHouseModal({
                name: trigger.getAttribute("data-house-name"),
                location: trigger.getAttribute("data-house-location"),
                description: trigger.getAttribute("data-house-description"),
                openings_label: trigger.getAttribute("data-house-openings"),
                registered_label: trigger.getAttribute("data-house-registered"),
                website_url: trigger.getAttribute("data-house-website"),
                logo_url: trigger.getAttribute("data-house-logo"),
                initials: trigger.getAttribute("data-house-initials"),
                openings: [],
            });
        });
    }

    // 4B. Sidebar Production House Search & Read-Only Discovery
    const houseSearchInput = document.getElementById("ts-house-search-input");
    const houseSearchStatus = document.getElementById("ts-house-search-status");
    const houseSearchResults = document.getElementById("ts-house-search-results");
    if (houseSearchInput && houseSearchStatus && houseSearchResults) {
        let houseSearchTimer = null;
        let houseSearchSeq = 0;

        const setHouseSearchStatus = (msg, isError = false) => {
            houseSearchStatus.textContent = msg;
            houseSearchStatus.className = "small mb-2 " + (isError ? "text-danger" : "text-secondary");
        };

        const renderHouseResults = (houses, query) => {
            houseSearchResults.innerHTML = "";
            if (!Array.isArray(houses) || houses.length === 0) {
                setHouseSearchStatus(query ? `No production houses found matching "${query}".` : "No active production houses found.");
                return;
            }
            setHouseSearchStatus(`${houses.length} matching production ${houses.length === 1 ? "house" : "houses"}${query ? ` for "${query}"` : ""}.`);
            houses.forEach(h => {
                const btn = document.createElement("button");
                btn.type = "button";
                btn.className = "ts-search-result-row w-100 text-start d-flex align-items-center gap-3 px-2 py-3 border-0 border-bottom bg-transparent";
                btn.setAttribute("data-house-id", String(h.id));

                const logoWrap = document.createElement("span");
                logoWrap.className = "rounded-2 border border-secondary d-inline-flex align-items-center justify-content-center small fw-semibold flex-shrink-0 overflow-hidden ts-search-logo-box";
                logoWrap.style.width = "44px";
                logoWrap.style.height = "44px";
                if (h.logo_url && /^(https?:\/\/|\.\.\/uploads\/)/i.test(h.logo_url)) {
                    const img = document.createElement("img");
                    img.src = h.logo_url;
                    img.alt = (h.name || "Production House") + " logo";
                    img.className = "w-100 h-100";
                    img.style.objectFit = "cover";
                    img.addEventListener("error", () => {
                        logoWrap.innerHTML = "";
                        logoWrap.textContent = h.initials || "TS";
                    }, { once: true });
                    logoWrap.appendChild(img);
                } else {
                    logoWrap.textContent = h.initials || "TS";
                }

                const meta = document.createElement("div");
                meta.className = "min-w-0 flex-fill";
                const topRow = document.createElement("div");
                topRow.className = "d-flex align-items-center gap-2 min-w-0";
                const nameEl = document.createElement("span");
                nameEl.className = "fw-semibold text-truncate ts-search-title";
                nameEl.textContent = h.name || "Production House";
                topRow.appendChild(nameEl);
                if (h.is_own) {
                    const ownBadge = document.createElement("span");
                    ownBadge.className = "badge text-bg-secondary flex-shrink-0";
                    ownBadge.style.fontSize = "0.68rem";
                    ownBadge.textContent = "Your House";
                    topRow.appendChild(ownBadge);
                }
                const subEl = document.createElement("div");
                subEl.className = "small text-secondary text-truncate";
                const openText = `${h.active_opening_count || 0} active ${h.active_opening_count === 1 ? "opening" : "openings"}`;
                subEl.textContent = [h.location || "Location not specified", openText].filter(Boolean).join(" · ");
                meta.appendChild(topRow);
                meta.appendChild(subEl);
                if (h.description) {
                    const descEl = document.createElement("div");
                    descEl.className = "small text-secondary text-truncate mt-1";
                    descEl.textContent = h.description;
                    meta.appendChild(descEl);
                }

                const cta = document.createElement("span");
                cta.className = "small fw-semibold flex-shrink-0 ts-search-cta";
                cta.textContent = "View Profile";

                btn.appendChild(logoWrap);
                btn.appendChild(meta);
                btn.appendChild(cta);
                btn.addEventListener("click", async () => {
                    btn.disabled = true;
                    try {
                        const res = await fetch("index1.php?ajax_house_profile=1&id=" + encodeURIComponent(String(h.id)), { credentials: "same-origin" });
                        const data = await res.json().catch(() => ({ ok: false, error: "Could not load profile." }));
                        if (!res.ok || !data.ok || !data.house) {
                            throw new Error(data.error || "Could not load profile.");
                        }
                        populateHouseModal(data.house);
                        if (houseModal && window.bootstrap && typeof window.bootstrap.Modal === "function") {
                            window.bootstrap.Modal.getOrCreateInstance(houseModal).show();
                        }
                    } catch (err) {
                        setHouseSearchStatus(err.message || "Could not load that production house profile.", true);
                    } finally {
                        btn.disabled = false;
                    }
                });
                houseSearchResults.appendChild(btn);
            });
        };

        const runHouseSearch = async () => {
            const q = houseSearchInput.value.trim();
            const mySeq = ++houseSearchSeq;
            if (q === "") {
                houseSearchResults.innerHTML = "";
                setHouseSearchStatus("Start typing to search registered production houses.");
                return;
            }
            setHouseSearchStatus("Searching...");
            try {
                const res = await fetch("index1.php?ajax_search_houses=1&q=" + encodeURIComponent(q), { credentials: "same-origin" });
                const data = await res.json().catch(() => ({ ok: false, error: "Unexpected server response." }));
                if (mySeq !== houseSearchSeq) return;
                if (!res.ok || !data.ok) {
                    throw new Error(data.error || "Search failed.");
                }
                renderHouseResults(data.houses, q);
            } catch (err) {
                if (mySeq !== houseSearchSeq) return;
                houseSearchResults.innerHTML = "";
                setHouseSearchStatus(err.message || "Search is temporarily unavailable. Please try again.", true);
            }
        };

        houseSearchInput.addEventListener("input", () => {
            if (houseSearchTimer) clearTimeout(houseSearchTimer);
            houseSearchTimer = setTimeout(runHouseSearch, 220);
        });
    }

    // 5. Custom owner-controlled Home Hero Media timing & transitions
    const customHero = document.getElementById("productionPortalCarousel");
    if (customHero && customHero.dataset.customHero === "1") {
        const slides = Array.from(customHero.querySelectorAll(".carousel-item"));
        const autoplay = customHero.dataset.heroAutoplay === "1";
        const nextIntervalMs = Math.max(0, parseInt(customHero.dataset.heroNextInterval || "0", 10)) * 1000;
        let currentIdx = Math.max(0, slides.findIndex(s => s.classList.contains("active")));
        let timer = null;

        const applyTransition = slide => {
            const sec = Math.max(0, parseInt(slide.dataset.itemTransition || "1", 10));
            slide.style.transitionDuration = `${sec}s`;
        };

        const showSlide = nextIdx => {
            if (slides.length === 0) return;
            const prev = slides[currentIdx];
            currentIdx = (nextIdx + slides.length) % slides.length;
            const next = slides[currentIdx];
            if (prev === next) return;

            applyTransition(prev);
            applyTransition(next);
            prev.classList.remove("active");
            const prevVid = prev.querySelector("video");
            if (prevVid) prevVid.pause();

            next.classList.add("active");
            const nextVid = next.querySelector("video");
            if (nextVid) {
                nextVid.currentTime = 0;
                nextVid.play().catch(() => {});
            }
            scheduleNext();
        };

        const scheduleNext = () => {
            if (timer) {
                clearTimeout(timer);
                timer = null;
            }
            if (!autoplay || slides.length <= 1) return;
            const cur = slides[currentIdx];
            const durMs = Math.max(1, parseInt(cur.dataset.itemDuration || "5", 10)) * 1000;
            timer = setTimeout(() => showSlide(currentIdx + 1), durMs + nextIntervalMs);
        };

        const prevBtn = document.getElementById("heroPrevBtn");
        const nextBtn = document.getElementById("heroNextBtn");
        if (prevBtn) prevBtn.addEventListener("click", () => showSlide(currentIdx - 1));
        if (nextBtn) nextBtn.addEventListener("click", () => showSlide(currentIdx + 1));

        slides.forEach(applyTransition);
        scheduleNext();
    }

    // 6. Applicant profile & authorized phone modal
    const appModal = document.getElementById("applicantProfileModal");
    if (appModal) {
        appModal.addEventListener("show.bs.modal", event => {
            const t = event.relatedTarget;
            if (!t) return;
            const setText = (id, val) => {
                const el = document.getElementById(id);
                if (el) el.textContent = val || "";
            };
            setText("applicantProfileTitle", t.getAttribute("data-applicant-name"));
            setText("applicantProfileSubtitle", [t.getAttribute("data-applicant-category"), t.getAttribute("data-applicant-headline")].filter(Boolean).join(" · "));
            setText("applicantProfileBio", t.getAttribute("data-applicant-bio"));
            setText("applicantProfileLocation", t.getAttribute("data-applicant-location"));
            setText("applicantProfileExp", t.getAttribute("data-applicant-experience"));
            setText("applicantProfileSkills", t.getAttribute("data-applicant-skills") || "None listed");
            setText("applicantProfileOpening", t.getAttribute("data-applicant-opening"));
            setText("applicantProfileCover", t.getAttribute("data-applicant-cover"));

            const phoneWrap = document.getElementById("applicantProfilePhoneWrap");
            if (phoneWrap) {
                const phone = (t.getAttribute("data-applicant-phone") || "").trim();
                phoneWrap.innerHTML = "";
                if (phone) {
                    const a = document.createElement("a");
                    a.href = "tel:" + phone.replace(/[^0-9+]/g, "");
                    a.className = "text-warning fw-semibold text-decoration-none";
                    a.textContent = phone;
                    phoneWrap.appendChild(a);
                } else {
                    const span = document.createElement("span");
                    span.className = "text-secondary";
                    span.textContent = "Phone number not shared / unavailable";
                    phoneWrap.appendChild(span);
                }
            }

            const srWrap = document.getElementById("applicantProfileShowreelWrap");
            const srLink = document.getElementById("applicantProfileShowreel");
            const srUrl = (t.getAttribute("data-applicant-showreel") || "").trim();
            if (srWrap && srLink) {
                if (/^https?:\/\//i.test(srUrl)) {
                    srLink.href = srUrl;
                    srWrap.hidden = false;
                } else {
                    srWrap.hidden = true;
                }
            }

            const mediaSec = document.getElementById("applicantProfileMediaSection");
            const mediaList = document.getElementById("applicantProfileMediaList");
            if (mediaSec && mediaList) {
                mediaList.innerHTML = "";
                let items = [];
                try {
                    items = JSON.parse(t.getAttribute("data-applicant-media") || "[]");
                } catch (_) {
                    items = [];
                }
                if (Array.isArray(items) && items.length > 0) {
                    items.forEach(item => {
                        if (!item || !item.url) return;
                        if (!/^(https?:\/\/|\.\.\/uploads\/)/i.test(item.url)) return;
                        const a = document.createElement("a");
                        a.href = item.url;
                        a.target = "_blank";
                        a.rel = "noopener noreferrer";
                        a.className = "btn btn-outline-light btn-sm";
                        a.textContent = item.title || item.media_type || "View media";
                        mediaList.appendChild(a);
                    });
                    mediaSec.hidden = mediaList.children.length === 0;
                } else {
                    mediaSec.hidden = true;
                }
            }
        });
    }

    // 7. Shared Edit Production House modal + live logo preview
    const bindLogoPreview = (inputId, previewId, errorId) => {
        const fileInput = document.getElementById(inputId);
        const preview = document.getElementById(previewId);
        const errBox = document.getElementById(errorId);
        if (!fileInput || !preview) return () => {};

        let activeBlobUrl = null;
        const allowedExt = /\.(jpe?g|png|webp)$/i;
        const maxBytes = 3 * 1024 * 1024;

        const clearBlob = () => {
            if (activeBlobUrl) {
                URL.revokeObjectURL(activeBlobUrl);
                activeBlobUrl = null;
            }
        };

        const renderInitial = () => {
            clearBlob();
            const originalSrc = (preview.getAttribute("data-original-src") || "").trim();
            const initials = preview.getAttribute("data-initials") || "TS";
            preview.innerHTML = "";
            if (originalSrc && /^(https?:\/\/|\.\.\/uploads\/)/i.test(originalSrc)) {
                const img = document.createElement("img");
                img.src = originalSrc;
                img.alt = "Production house logo";
                preview.appendChild(img);
            } else {
                const span = document.createElement("span");
                span.className = "fw-semibold text-secondary fs-5";
                span.textContent = initials;
                preview.appendChild(span);
            }
        };

        const showError = msg => {
            if (!errBox) return;
            if (msg) {
                errBox.textContent = msg;
                errBox.hidden = false;
            } else {
                errBox.textContent = "";
                errBox.hidden = true;
            }
        };

        fileInput.addEventListener("change", () => {
            const file = fileInput.files && fileInput.files[0];
            if (!file) {
                showError("");
                renderInitial();
                return;
            }
            if (!allowedExt.test(file.name) || (file.type && !/^image\/(jpeg|png|webp)$/i.test(file.type))) {
                fileInput.value = "";
                renderInitial();
                showError("Please choose a valid JPG, PNG, or WebP image file.");
                return;
            }
            if (file.size <= 0 || file.size > maxBytes) {
                fileInput.value = "";
                renderInitial();
                showError("Image must be 3 MB or smaller.");
                return;
            }
            showError("");
            clearBlob();
            activeBlobUrl = URL.createObjectURL(file);
            preview.innerHTML = "";
            const img = document.createElement("img");
            img.src = activeBlobUrl;
            img.alt = "Selected logo preview";
            preview.appendChild(img);
        });

        return () => {
            fileInput.value = "";
            showError("");
            renderInitial();
        };
    };

    bindLogoPreview("setupHouseLogoFile", "setupHouseLogoPreview", "setupHouseLogoError");
    const resetEditLogoPreview = bindLogoPreview("editHouseLogoFile", "editHouseLogoPreview", "editHouseLogoError");

    const editHouseModal = document.getElementById("editHouseModal");
    if (editHouseModal) {
        const returnInput = document.getElementById("editHouseReturnSection");
        editHouseModal.addEventListener("show.bs.modal", event => {
            const trigger = event.relatedTarget;
            if (trigger && returnInput) {
                const src = trigger.getAttribute("data-edit-source");
                if (src === "home" || src === "profiles") {
                    returnInput.value = src;
                }
            }
        });
        editHouseModal.addEventListener("hidden.bs.modal", () => {
            resetEditLogoPreview();
        });
        if (editHouseModal.getAttribute("data-auto-open-edit-house") === "1" && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(editHouseModal).show();
        }
    }

    // 8. Global Dark / Light theme toggle (shared talentspread_theme key)
    const THEME_KEY = "talentspread_theme";
    const applyPortalTheme = (theme, persist) => {
        const next = theme === "light" ? "light" : "dark";
        document.documentElement.setAttribute("data-theme", next);
        document.documentElement.setAttribute("data-bs-theme", next);
        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) meta.setAttribute("content", next === "light" ? "#ffffff" : "#07080a");
        const label = next === "light" ? "Switch to dark mode" : "Switch to light mode";
        const textLabel = next === "light" ? "Dark Mode" : "Light Mode";
        document.querySelectorAll("[data-theme-toggle]").forEach(btn => {
            btn.setAttribute("aria-label", label);
            btn.setAttribute("title", label);
            btn.setAttribute("aria-pressed", next === "light" ? "true" : "false");
            const span = btn.querySelector(".ts-theme-label");
            if (span) span.textContent = textLabel;
        });
        if (persist) {
            try { window.localStorage.setItem(THEME_KEY, next); } catch (_) {}
        }
    };
    const initialTheme = document.documentElement.getAttribute("data-theme") === "light" ? "light" : "dark";
    applyPortalTheme(initialTheme, false);
    document.querySelectorAll("[data-theme-toggle]").forEach(btn => {
        btn.addEventListener("click", () => {
            const cur = document.documentElement.getAttribute("data-theme") === "light" ? "light" : "dark";
            applyPortalTheme(cur === "light" ? "dark" : "light", true);
        });
    });
    window.addEventListener("storage", event => {
        if (event.key === THEME_KEY) {
            applyPortalTheme(event.newValue === "light" ? "light" : "dark", false);
        }
    });

});
