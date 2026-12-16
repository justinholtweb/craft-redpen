/* global Craft, $ */

/**
 * RedPen's review panel.
 *
 * On draft values: Craft 5's entry editor autosaves to a draft continuously, so the *saved* element
 * already reflects what is on screen. That is far more reliable than scraping the DOM — reconstructing
 * nested Matrix values from input names is fragile and silently wrong the moment Craft changes its
 * markup. So the panel asks the element editor to flush any pending changes, then checks the element.
 *
 * The endpoint still accepts posted values for callers that have them; the panel just does not need to
 * guess.
 */
(function() {
    'use strict';

    var SEVERITY_ORDER = ['error', 'warning', 'notice'];

    function RedPenPanel(container) {
        this.$container = $(container);
        this.elementId = this.$container.data('element-id');
        this.siteId = this.$container.data('site-id');
        this.checkOnLoad = !!this.$container.data('check-on-load');
        this.canDismiss = !!this.$container.data('can-dismiss');
        this.running = false;

        this.$button = this.$container.find('[data-redpen-check]');
        this.$body = this.$container.find('[data-redpen-body]');

        this.bind();

        if (this.checkOnLoad) {
            this.check();
        }
    }

    RedPenPanel.prototype.bind = function() {
        var self = this;

        this.$button.on('click', function(e) {
            e.preventDefault();
            self.check();
        });

        // Delegated, since the issue list is replaced on every check.
        this.$body.on('click', '[data-redpen-goto]', function(e) {
            e.preventDefault();
            self.reveal($(this).closest('.redpen-issue').data('path'));
        });

        this.$body.on('click', '[data-redpen-dismiss]', function(e) {
            e.preventDefault();
            self.dismiss($(this).closest('.redpen-issue'));
        });
    };

    /**
     * Flushes any pending draft save, so the check sees current content.
     *
     * Returns a promise that resolves either way — a failed autosave should still let the review run
     * against the last saved state rather than leaving the editor with a dead button.
     */
    RedPenPanel.prototype.flushDraft = function() {
        var editor = null;

        try {
            editor = $('#main-form').data('elementEditor') || (Craft.cp && Craft.cp.elementEditor) || null;
        } catch (e) {
            editor = null;
        }

        if (!editor) {
            return Promise.resolve(null);
        }

        // The editor may have moved to a provisional draft since the page rendered (e.g. on the first
        // edit), so read its element id after saving rather than trusting the one in the panel markup.
        var currentId = function() {
            var id = editor.settings && editor.settings.elementId;
            return id ? id : null;
        };

        // checkForm() saves only when the form differs from what was last saved, so an untouched
        // entry stays untouched; saveDraft() always saves and would mark it "Edited" (issue #2).
        // Passing saveDraft=true makes it save even where autosave is off, so the check sees edits.
        var result;

        try {
            if (typeof editor.checkForm === 'function') {
                result = editor.checkForm(false, true);
            } else if (typeof editor.saveDraft === 'function') {
                result = editor.saveDraft();
            }
        } catch (e) {
            result = null;
        }

        return Promise.resolve(result)
            .catch(function() {})
            .then(currentId);
    };

    RedPenPanel.prototype.check = function() {
        var self = this;

        if (this.running || !this.elementId) {
            return;
        }

        this.running = true;
        this.$button.addClass('loading').attr('disabled', true);

        this.flushDraft().then(function(editorElementId) {
            // Follow the editor onto its draft. Dismissals are keyed by the canonical entry server-side,
            // so dismissing from a draft and from the entry itself land in the same place.
            if (editorElementId) {
                self.elementId = editorElementId;
            }

            return Craft.sendActionRequest('POST', 'redpen/review/check', {
                data: {
                    elementId: self.elementId,
                    siteId: self.siteId
                }
            });
        }).then(function(response) {
            self.render(response.data);
        }).catch(function(error) {
            var message = (error && error.response && error.response.data && error.response.data.message)
                || Craft.t('redpen', 'Couldn’t review this content.');
            self.$body.html($('<div class="redpen-panel__empty"></div>').text(message));
        }).finally(function() {
            self.running = false;
            self.$button.removeClass('loading').attr('disabled', false);
        });
    };

    RedPenPanel.prototype.render = function(data) {
        this.$body.empty();

        var issues = (data && data.issues) || [];
        var counts = (data && data.counts) || {};

        this.$body.append(this.renderHeader(data));

        if (!issues.length) {
            this.$body.append(
                $('<div class="redpen-panel__empty"></div>').text(Craft.t('redpen', 'No issues found.'))
            );
        } else {
            this.$body.append(this.renderCounts(counts));

            var $list = $('<ul class="redpen-panel__issues"></ul>');

            for (var i = 0; i < issues.length; i++) {
                $list.append(this.renderIssue(issues[i]));
            }

            this.$body.append($list);
        }

        if (data && data.backendFailures && Object.keys(data.backendFailures).length) {
            this.$body.append(this.renderFailures(data.backendFailures));
        }

        this.$body.append(this.renderFooter(data));
    };

    RedPenPanel.prototype.renderHeader = function(data) {
        var score = (data && typeof data.score === 'number') ? data.score : 100;
        var band = score >= 90 ? 'good' : (score >= 70 ? 'fair' : 'poor');

        var $header = $('<div class="redpen-panel__header"></div>');
        var $score = $('<div class="redpen-panel__score redpen-panel__score--' + band + '"></div>');

        $score.append($('<span class="redpen-panel__score-value"></span>').text(Math.round(score)));
        $score.append($('<span></span>').text('/100'));
        $header.append($score);

        if (data && data.profile && data.profile.name) {
            $header.append($('<span class="redpen-panel__timing"></span>').text(data.profile.name));
        }

        return $header;
    };

    RedPenPanel.prototype.renderCounts = function(counts) {
        var $counts = $('<div class="redpen-panel__counts"></div>');
        var labels = {
            error: Craft.t('redpen', 'errors'),
            warning: Craft.t('redpen', 'warnings'),
            notice: Craft.t('redpen', 'notices')
        };

        for (var i = 0; i < SEVERITY_ORDER.length; i++) {
            var severity = SEVERITY_ORDER[i];
            var count = counts[severity] || 0;

            if (!count) {
                continue;
            }

            var $count = $('<span class="redpen-count"></span>');
            $count.append($('<span class="redpen-dot redpen-dot--' + severity + '"></span>'));
            $count.append($('<span></span>').text(count + ' ' + labels[severity]));
            $counts.append($count);
        }

        return $counts;
    };

    RedPenPanel.prototype.renderIssue = function(issue) {
        var $issue = $('<li class="redpen-issue"></li>')
            .attr('data-path', issue.path || '')
            .attr('data-rule', issue.ruleId || '')
            .attr('data-hash', issue.textHash || '');

        var $head = $('<div class="redpen-issue__head"></div>');
        $head.append($('<span class="redpen-dot redpen-dot--' + (issue.severity || 'notice') + '"></span>'));

        var $body = $('<div class="redpen-issue__body"></div>');

        // .text() throughout: messages quote the editor's own copy, which may contain anything.
        $body.append($('<div class="redpen-issue__message"></div>').text(issue.message || ''));

        var meta = [];
        if (issue.label) {
            meta.push(issue.label);
        }
        if (issue.ruleId) {
            meta.push(issue.ruleId);
        }
        $body.append($('<div class="redpen-issue__meta"></div>').text(meta.join(' · ')));

        if (issue.excerpt) {
            $body.append($('<div class="redpen-issue__excerpt"></div>').text(issue.excerpt));
        }

        var $actions = $('<div class="redpen-issue__actions"></div>');

        if (issue.path) {
            $actions.append(
                $('<button type="button" class="redpen-issue__action" data-redpen-goto></button>')
                    .text(Craft.t('redpen', 'Show me'))
            );
        }

        if (this.canDismiss && issue.textHash) {
            $actions.append(
                $('<button type="button" class="redpen-issue__action" data-redpen-dismiss></button>')
                    .text(Craft.t('redpen', 'Dismiss'))
            );
        }

        if ($actions.children().length) {
            $body.append($actions);
        }

        $head.append($body);
        $issue.append($head);

        return $issue;
    };

    RedPenPanel.prototype.renderFailures = function(failures) {
        var lines = [];

        for (var handle in failures) {
            if (Object.prototype.hasOwnProperty.call(failures, handle)) {
                lines.push(handle + ': ' + failures[handle]);
            }
        }

        return $('<div class="redpen-panel__failures"></div>').text(
            Craft.t('redpen', 'Part of this review didn’t run.') + ' ' + lines.join(' — ')
        );
    };

    RedPenPanel.prototype.renderFooter = function(data) {
        var $footer = $('<div class="redpen-panel__footer"></div>');

        if (data && typeof data.durationMs === 'number') {
            $footer.append(
                $('<span class="redpen-panel__timing"></span>').text(
                    Craft.t('redpen', '{count} fields in {ms}ms', {
                        count: data.fragmentCount || 0,
                        ms: data.durationMs
                    })
                )
            );
        }

        return $footer;
    };

    /**
     * Scrolls to the field an issue belongs to and flashes it.
     *
     * Paths look like `body` or `tpMatrix.0.tpBlockText`. Resolution is best-effort and degrades to the
     * outermost field it can find, because guessing wrong is better than a button that does nothing.
     */
    RedPenPanel.prototype.reveal = function(path) {
        if (!path) {
            return;
        }

        var segments = String(path).split('.');
        var $scope = $('#main-form, #content').first();

        if (!$scope.length) {
            $scope = $(document.body);
        }

        var $target = this.findField($scope, segments[0]);

        if (!$target || !$target.length) {
            return;
        }

        var $best = $target;

        for (var i = 1; i < segments.length; i++) {
            var segment = segments[i];

            if (/^\d+$/.test(segment)) {
                // A block index within a Matrix field.
                var $blocks = $best.find('.matrixblock, .nested-element-card, [data-type$="Entry"]').filter(function() {
                    return !$(this).parent().closest('.matrixblock').length;
                });

                var $block = $blocks.eq(parseInt(segment, 10));

                if ($block.length) {
                    $best = $block;
                }

                continue;
            }

            var $nested = this.findField($best, segment);

            if ($nested && $nested.length) {
                $best = $nested;
            }
        }

        this.scrollTo($best);
    };

    RedPenPanel.prototype.findField = function($scope, handle) {
        if (handle === 'title') {
            var $title = $('#title-field');
            return $title.length ? $title : $('#title').closest('.field');
        }

        // Craft renders field wrappers as `#fields-<handle>-field`, but nested and namespaced layouts
        // suffix the id, so match on the ending rather than the whole thing.
        var selectors = [
            '#fields-' + handle + '-field',
            '[id$="fields-' + handle + '-field"]',
            '[data-attribute="' + handle + '"]',
            '[name="fields[' + handle + ']"]'
        ];

        for (var i = 0; i < selectors.length; i++) {
            var $found;

            try {
                $found = $scope.find(selectors[i]).first();
            } catch (e) {
                continue;
            }

            if ($found.length) {
                return $found.hasClass('field') ? $found : ($found.closest('.field').length ? $found.closest('.field') : $found);
            }
        }

        return null;
    };

    RedPenPanel.prototype.scrollTo = function($target) {
        var element = $target.get(0);

        if (!element) {
            return;
        }

        // A field on an inactive layout tab has no box, so scrolling to it does nothing until its tab shows.
        this.selectTabFor($target);

        if (typeof element.scrollIntoView === 'function') {
            element.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        $target.addClass('redpen-target-flash');

        setTimeout(function() {
            $target.removeClass('redpen-target-flash');
        }, 1700);
    };

    /**
     * Activates the field layout tab that contains $target, if it is not already showing.
     *
     * Craft renders each tab's contents as a `.flex-fields[role="tabpanel"]` (namespaced in slideouts)
     * and its link as `a[role="tab"][aria-controls=<pane id>]`. The Craft.Tabs instance lives in the
     * data of the tablist's parent, and its `selectTab` listeners are what unhide the pane; going
     * through it keeps the tab bar and ARIA state in step. Clicking the link is the fallback.
     */
    RedPenPanel.prototype.selectTabFor = function($target) {
        var $pane = $target.closest('[role="tabpanel"], .flex-fields');

        if (!$pane.length || !$pane.hasClass('hidden')) {
            return;
        }

        var paneId = $pane.attr('id');

        if (!paneId) {
            return;
        }

        var $link = $('a[role="tab"]').filter(function() {
            var $a = $(this);
            return $a.attr('aria-controls') === paneId || $a.attr('href') === '#' + paneId;
        }).first();

        if (!$link.length) {
            // No tab bar to drive: show the pane directly rather than leave the button dead.
            $pane.removeClass('hidden');
            return;
        }

        var tabs = $link.closest('[role="tablist"]').parent().data('tabs');

        if (tabs && typeof tabs.selectTab === 'function') {
            // Don't pull focus to the tab bar; we're about to scroll to and flash the field instead.
            tabs.selectTab($link, false);
        } else {
            $link.trigger('click');
        }
    };

    RedPenPanel.prototype.dismiss = function($issue) {
        var self = this;

        if ($issue.hasClass('redpen-issue--dismissing')) {
            return;
        }

        $issue.addClass('redpen-issue--dismissing');
        $issue.find('button').attr('disabled', true);

        Craft.sendActionRequest('POST', 'redpen/review/dismiss', {
            data: {
                elementId: this.elementId,
                siteId: this.siteId,
                ruleId: $issue.data('rule'),
                textHash: $issue.data('hash')
            }
        }).then(function() {
            var hash = $issue.data('hash');

            $issue.slideUp(140, function() {
                $issue.remove();
                self.offerUndo(hash);
            });
        }).catch(function(error) {
            $issue.removeClass('redpen-issue--dismissing');
            $issue.find('button').attr('disabled', false);
            Craft.cp.displayError(
                (error && error.response && error.response.data && error.response.data.message) || null
            );
        });
    };

    /**
     * A dismissal is easy to misclick, and the issue vanishes when it happens — so offer the way back.
     */
    RedPenPanel.prototype.offerUndo = function(hash) {
        var self = this;
        var $undo = $('<div class="redpen-panel__failures"></div>');

        $undo.append($('<span></span>').text(Craft.t('redpen', 'Issue dismissed.') + ' '));
        $undo.append(
            $('<button type="button" class="redpen-issue__action"></button>')
                .text(Craft.t('redpen', 'Undo'))
                .on('click', function() {
                    Craft.sendActionRequest('POST', 'redpen/review/undismiss', {
                        data: {
                            elementId: self.elementId,
                            siteId: self.siteId,
                            textHash: hash
                        }
                    }).then(function() {
                        $undo.remove();
                        self.check();
                    }).catch(function() {
                        Craft.cp.displayError(null);
                    });
                })
        );

        this.$body.append($undo);
    };

    Craft.RedPenPanel = RedPenPanel;

    $(function() {
        $('[data-redpen-panel]').each(function() {
            if (!$(this).data('redpenInitialised')) {
                $(this).data('redpenInitialised', true);
                new RedPenPanel(this);
            }
        });
    });
})();
