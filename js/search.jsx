/** @jsx h */
/** @jsxFrag Fragment */
import { h, Fragment } from 'preact';
import instantsearch from 'instantsearch.js';
import { liteClient as algoliasearch } from 'algoliasearch/lite';
import historyRouter from 'instantsearch.js/es/lib/routers/history';
import { connectSearchBox, connectCurrentRefinements, connectRefinementList } from 'instantsearch.js/es/connectors';
import { hits, pagination, clearRefinements, menu, numericMenu, refinementList, toggleRefinement, configure, panel } from 'instantsearch.js/es/widgets';

// this file is imported by app.js ahead of every other module, so an unguarded lookup here would
// take out view.js, the tooltips and the bootstrap data-api handlers on any page without the search
var searchQueryInput = document.getElementById('search_query_query');
if (searchQueryInput) {
    searchQueryInput.addEventListener('keydown', function (e) {
        if (e.keyCode === 13) {
            e.preventDefault();
        }
    });
}

// Add accessibility functionality:
// "Press '/' to focus the searchbar".
document.addEventListener('keydown', function (e) {
    if (e.key !== '/') {
        return;
    }
    var searchInput = document.getElementById('search_query_query');
    // Just ignore if we can't find the search input for some reason maybe we are on a page without it.
    if (!searchInput) {
        return;
    }
    // Ignore while the user is typing into a field. Not just INPUT: package names contain a slash
    // (acme/console), and the support forms take them in a textarea.
    var active = document.activeElement;
    if (active && (active.tagName === 'INPUT' || active.tagName === 'TEXTAREA' || active.tagName === 'SELECT' || active.isContentEditable)) {
        return;
    }
    searchInput.focus();
    // Prevent '/' being inserted on focus.
    e.preventDefault();
});

// avoid reflective XSS issues
if (decodeURI(location.search).match(/[<>]/)) {
    location.replace(location.origin + location.pathname);
}

var isSearchPage = location.pathname === '/search/';
var originalPathname = location.pathname;
var searchClient = algoliasearch(algoliaConfig.app_id, algoliaConfig.search_key);
var indexName = algoliaConfig.index_name;
var searchThrottle = null;

var customSearchClient = {
    ...searchClient,
    search: function (requests) {
        var transformedRequests = requests.map(function (req) {
            var params = Object.assign({}, req.params);
            if (params.query) {
                params.query = params.query.replace(/([^\s])-/g, '$1--');
            }
            return Object.assign({}, req, { params: params });
        });
        return new Promise(function (resolve, reject) {
            if (searchThrottle) { clearTimeout(searchThrottle); }
            searchThrottle = setTimeout(function () {
                searchClient.search(transformedRequests).then(resolve).catch(reject);
            }, 300);
        });
    },
};

// Collapses the hero (see css/app.scss .wrapper-search-hero.search-active) when a search becomes
// active. The initial state is rendered server-side by search_section.html.twig, so this only has
// to follow later state changes.
function toggleHero(hasSearch) {
    var hero = document.querySelector('.wrapper-search-hero');
    if (hero) {
        hero.classList.toggle('search-active', hasSearch);
    }
}

// The URL holds a range key rather than a timestamp so shared links stay meaningful. Starts are
// rounded to the UTC day so the menu options keep matching the refinement for the whole day.
var RELEASED_RANGES = [
    { key: 'week', label: 'Past week', days: 7 },
    { key: 'month', label: 'Past month', days: 30 },
    { key: '3months', label: 'Past 3 months', days: 90 },
    { key: 'year', label: 'Past year', days: 365 },
];
function releasedValue(range) {
    var startOfToday = Math.floor(Date.now() / 86400000) * 86400;
    return (startOfToday - range.days * 86400) + ':';
}
function findReleasedRange(predicate) {
    return RELEASED_RANGES.filter(predicate)[0];
}

// Show search container on initial load if URL has search params
var urlParams = new URLSearchParams(window.location.search);
var hasQuery = (urlParams.get('query') || '').trim() !== '' || (urlParams.get('q') || '').trim() !== '';
var hasFilters = urlParams.get('type') || urlParams.get('tags') || urlParams.get('license') || urlParams.get('released') || urlParams.get('vendor') || urlParams.get('hide_abandoned');
if (!isSearchPage && !hasQuery && hasFilters) {
    // Redirect to canonical /search/ URL with the filter params
    location.replace('/search/' + location.search);
} else if (hasQuery || (isSearchPage && hasFilters)) {
    document.querySelector('#search-container').classList.remove('d-none');
}

var opts = {
    indexName: indexName,
    searchClient: customSearchClient,
    onStateChange: function ({ uiState, setUiState }) {
        var indexState = uiState[indexName] || {};
        var searchResults = document.querySelector('#search-container');

        var hasQuery = indexState.query && indexState.query.trim() !== '';
        var refined = indexState.refinementList || {};
        var hasFilters = (indexState.menu && indexState.menu.type)
            || (refined.tags && refined.tags.length > 0)
            || (refined['meta.license'] && refined['meta.license'].length > 0)
            || (refined.package_organisation && refined.package_organisation.length > 0)
            || (indexState.toggle && indexState.toggle.abandoned)
            || (indexState.numericMenu && Object.keys(indexState.numericMenu).length > 0);
        var hasSearch = hasQuery || (isSearchPage && hasFilters);

        toggleHero(hasSearch);

        if (!hasSearch) {
            searchResults.classList.add('d-none');
        } else {
            searchResults.classList.remove('d-none');
        }

        // Force focus to prevent algolia from overwriting input with transformed value
        if (indexState.query && indexState.query.match(/-/)) {
            document.getElementById('search_query_query').focus();
        }

        // Security advisory redirect
        if (indexState.query && (
            indexState.query.match(/^PKSA-.{14}$/) ||
            indexState.query.match(/^GHSA-.{14}$/) ||
            indexState.query.match(/^CVE-\d{4}-\d+$/)
        )) {
            document.location.href = "/security-advisories/" + indexState.query;
            return;
        }

        setUiState(uiState);
    },
    routing: {
        router: historyRouter({
            createURL: function ({ qsModule, routeState, location }) {
                var queryString = qsModule.stringify(routeState);
                var protocol = location.protocol;
                var hostname = location.hostname;
                var port = location.port ? ':' + location.port : '';
                // Use /search/ as base path when there are search params, otherwise restore original path
                var pathname = queryString ? '/search/' : originalPathname;
                return protocol + '//' + hostname + port + pathname + (queryString ? '?' + queryString : '') + location.hash;
            },
        }),
        stateMapping: {
            stateToRoute: function (uiState) {
                var indexUiState = uiState[indexName] || {};
                var refined = indexUiState.refinementList || {};
                return {
                    query: indexUiState.query && indexUiState.query.replace(/([^\s])--/g, '$1-'),
                    type: indexUiState.menu && indexUiState.menu.type,
                    tags: refined.tags && refined.tags.join('~'),
                    license: refined['meta.license'] && refined['meta.license'].join('~'),
                    released: indexUiState.numericMenu && indexUiState.numericMenu['meta.released_ts']
                        ? (findReleasedRange(function (range) { return releasedValue(range) === indexUiState.numericMenu['meta.released_ts']; }) || {}).key
                        : undefined,
                    vendor: refined.package_organisation && refined.package_organisation.join('~'),
                    hide_abandoned: indexUiState.toggle && indexUiState.toggle.abandoned ? '1' : undefined,
                    page: indexUiState.page,
                };
            },
            routeToState: function (routeState) {
                if (routeState.q) {
                    routeState.query = routeState.q;
                }

                var releasedRange = findReleasedRange(function (range) { return range.key === routeState.released; });

                var hasQuery = routeState.query && routeState.query.trim() !== '';
                var hasFilters = (routeState.type && routeState.type !== '')
                    || (routeState.tags && routeState.tags !== '')
                    || (routeState.license && routeState.license !== '')
                    || releasedRange
                    || (routeState.vendor && routeState.vendor !== '')
                    || routeState.hide_abandoned === '1';
                if (!hasQuery && !(isSearchPage && hasFilters)) {
                    return { [indexName]: {} };
                }

                return {
                    [indexName]: {
                        query: routeState.query || '',
                        menu: {
                            type: routeState.type
                        },
                        refinementList: {
                            tags: routeState.tags && routeState.tags.replace(/[\s-]+/g, ' ').split('~'),
                            'meta.license': routeState.license && routeState.license.split('~'),
                            package_organisation: routeState.vendor && routeState.vendor.split('~'),
                        },
                        toggle: routeState.hide_abandoned === '1' ? { abandoned: true } : undefined,
                        numericMenu: releasedRange ? { 'meta.released_ts': releasedValue(releasedRange) } : undefined,
                        page: routeState.page,
                    }
                };
            },
        },
    },
};

// If the search does not work (for example if the environment does not have
// algolia configured), we don't want to break the entire page, so we wrap it in
// a try/catch.
var search;
try {
    search = instantsearch(opts);
} catch (e) {
    console.error('Error initializing search', e);
    // We create a dummy search object with a no-op addWidgets and start function
    // to avoid errors in the rest of the code.
    search = {
        addWidgets: function() {},
        start: function() {},
        on: function() {},
    };
}

var customSearchBox = connectSearchBox(function (renderOptions, isFirstRender) {
    var query = renderOptions.query;
    var refine = renderOptions.refine;
    var input = document.getElementById('search_query_query');

    if (isFirstRender) {
        input.addEventListener('input', function (e) { refine(e.target.value); });
        if (location.pathname === '/' || location.pathname === '/explore/') {
            input.focus();
        }
    }

    // Only sync value when input is NOT focused — prevents cursor jumping
    if (document.activeElement !== input && input.value !== query) {
        input.value = query;
    }
});

function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (char) {
        return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char];
    });
}

// value is escaped HTML with <mark> highlights, so a cut must not split a tag or an entity
function truncateHighlight(html, maxLength) {
    if (html.length <= maxLength) {
        return html;
    }

    var truncated = html.substring(0, maxLength).replace(/<[^>]*$/, '').replace(/&[#a-z0-9]*$/i, '');
    if ((truncated.match(/<mark>/g) || []).length > (truncated.match(/<\/mark>/g) || []).length) {
        truncated += '</mark>';
    }

    return truncated;
}

var customCurrentRefinements = connectCurrentRefinements(function (renderOptions) {
    var items = renderOptions.items;
    var refine = renderOptions.refine;
    var container = document.querySelector('.search-facets-active-filters');
    var wrapper = document.querySelector('.search-facets-active-filters-wrapper');

    if (wrapper) {
        wrapper.style.display = items.length > 0 ? '' : 'none';
    }

    var attributeLabels = { tags: 'tag', 'meta.license': 'license', package_organisation: 'vendor' };
    function chipText(item, refinement) {
        if (item.attribute === 'abandoned') {
            return 'abandoned: hidden';
        }
        if (item.attribute === 'meta.released_ts') {
            var range = findReleasedRange(function (r) { return parseInt(releasedValue(r), 10) === refinement.value; });
            return 'released: ' + (range ? range.label.toLowerCase() : refinement.label);
        }

        return (attributeLabels[item.attribute] || item.attribute) + ': ' + refinement.label;
    }

    var html = '';
    items.forEach(function (item) {
        item.refinements.forEach(function (refinement) {
            html += '<span class="badge bg-primary active-filter-item">'
                + escapeHtml(chipText(item, refinement))
                + '<button type="button" class="btn-close btn-close-white active-filter-remove" aria-label="Remove filter" data-attribute="' + escapeHtml(item.attribute) + '" data-value="' + escapeHtml(refinement.label) + '"></button>'
                + '</span>';
        });
    });
    container.innerHTML = html;

    container.querySelectorAll('.active-filter-remove').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var attribute = btn.getAttribute('data-attribute');
            var value = btn.getAttribute('data-value');
            items.forEach(function (item) {
                if (item.attribute === attribute) {
                    item.refinements.forEach(function (refinement) {
                        if (refinement.label === value) {
                            refine(refinement);
                        }
                    });
                }
            });
        });
    });
});

var panelMenu = panel({ templates: { header: function () { return 'Package type'; } } })(menu);
var panelRefinementList = panel({
    templates: { header: function () { return 'Tags'; } },
    hidden: function (_ref) { return _ref.items.length === 0; },
})(refinementList);
var panelLicense = panel({
    templates: { header: function () { return 'License'; } },
    hidden: function (_ref) { return _ref.items.length === 0; },
})(refinementList);
// no sidebar panel, the vendor filter is only reachable via ?vendor= links such as the vendor page's search form
var virtualVendorFilter = connectRefinementList(function () {});
var panelReleased = panel({ templates: { header: function () { return 'Released'; } } })(numericMenu);


function PackageHit(hit) {
    // _highlightResult is already escaped by instantsearch (escapeHTML), raw hit fields are not
    var nameHighlight = hit._highlightResult && hit._highlightResult.name ? hit._highlightResult.name.value : escapeHtml(hit.name);
    var descHighlight = hit._highlightResult && hit._highlightResult.description ? hit._highlightResult.description.value : escapeHtml(hit.description || '');

    return (
        <div data-url={hit.url} class="col-12 package-item">
            <div class="row">
                <div class="col-md-9 col-xl-10">
                    <p class="float-end language">{hit.language || ''}</p>
                    <h4 class="font-bold">
                        <a href={hit.url} tabindex="2" rel="nofollow noindex" dangerouslySetInnerHTML={{ __html: nameHighlight }} />
                        {hit.extension ? <span title="PIE installable extension package">🥧</span> : null}
                        {hit.virtual ? <Fragment>{' '}<small>(Virtual Package)</small></Fragment> : null}
                    </h4>
                    <p dangerouslySetInnerHTML={{ __html: descHighlight }} />
                    {hit.abandoned ? (
                        <p class="abandoned">
                            <i class="bi bi-exclamation-circle-fill" /> Abandoned!
                            {hit.replacementPackageUrl ? (
                                <Fragment>{' '}See <a href={hit.replacementPackageUrl} rel="nofollow noindex">{hit.replacementPackage}</a></Fragment>
                            ) : hit.replacementPackage ? (
                                <Fragment>{' '}See {hit.replacementPackage}</Fragment>
                            ) : null}
                        </p>
                    ) : null}
                </div>
                <div class="col-md-3 col-xl-2">
                    {hit.meta ? (
                        <p class="metadata">
                            <span class="metadata-block"><i class="bi bi-download" />{' '}{hit.meta.downloads_formatted}</span>
                            <span class="metadata-block"><i class="bi bi-star-fill" />{' '}{hit.meta.favers_formatted}</span>
                        </p>
                    ) : null}
                </div>
            </div>
        </div>
    );
}

search.addWidgets([
    customSearchBox({}),

    hits({
        container: '.search-list',
        transformItems: function (items) {
            return items.map(function (hit) {
                hit.url = '/packages/' + hit.name;
                if (hit.type === 'virtual-package') {
                    hit.virtual = true;
                    hit.url = '/providers/' + hit.name;
                }

                if (hit._highlightResult && hit._highlightResult.description && hit._highlightResult.description.value) {
                    hit._highlightResult.description.value = truncateHighlight(hit._highlightResult.description.value, 200);
                }

                hit.replacementPackageUrl = null;
                if (hit.replacementPackage) {
                    if (/^https?:\/\//i.test(hit.replacementPackage)) {
                        hit.replacementPackageUrl = hit.replacementPackage;
                    } else if (/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/.test(hit.replacementPackage)) {
                        hit.replacementPackageUrl = '/packages/' + hit.replacementPackage;
                    }
                }

                return hit;
            });
        },
        templates: {
            empty: function () { return 'No packages found.'; },
            item: function (hit) { return PackageHit(hit); },
        },
        cssClasses: {
            root: 'packages',
            item: 'row',
        },
    }),

    pagination({
        container: '.pagination-mount',
        totalPages: 20,
        scrollTo: '#search_query_query',
        showFirst: false,
        showLast: false,
        cssClasses: {
            list: 'pagination justify-content-center',
            item: 'page-item',
            link: 'page-link',
            selectedItem: 'active',
            disabledItem: 'disabled',
        },
    }),

    clearRefinements({
        container: '.search-facets-clear-all',
        templates: {
            resetLabel: function () { return 'Clear all'; },
        },
    }),

    customCurrentRefinements({ excludedAttributes: ['query'] }),

    panelMenu({
        container: '.search-facets-type',
        attribute: 'type',
        limit: 15,
    }),

    toggleRefinement({
        container: '.search-facets-abandoned',
        attribute: 'abandoned',
        on: 0,
        templates: {
            labelText: function () { return 'Hide abandoned packages'; },
        },
        cssClasses: {
            checkbox: 'form-check-input',
        },
    }),

    virtualVendorFilter({ attribute: 'package_organisation' }),

    panelLicense({
        container: '.search-facets-license',
        attribute: 'meta.license',
        limit: 10,
        showMore: true,
        cssClasses: {
            checkbox: 'form-check-input',
        },
    }),

    panelReleased({
        container: '.search-facets-released',
        attribute: 'meta.released_ts',
        items: [
            { label: 'Any time' },
        ].concat(RELEASED_RANGES.map(function (range) {
            return { label: range.label, start: parseInt(releasedValue(range), 10) };
        })),
    }),

    panelRefinementList({
        container: '.search-facets-tags',
        attribute: 'tags',
        limit: 15,
        showMore: true,
        searchable: true,
        cssClasses: {
            checkbox: 'form-check-input',
            searchableForm: 'input-group input-group-sm',
            searchableInput: 'form-control',
            searchableSubmit: 'search-facets-searchbox-btn',
            searchableReset: 'search-facets-searchbox-btn',
        },
    }),
]);

if (location.href.match(/\/extensions/)) {
    search.addWidgets([configure({ filters: 'extension = 1' })]);
}

search.on('render', function () {
    document.querySelectorAll('#search-container a[href]').forEach(function (link) {
        if (!link.getAttribute('rel')) {
            link.setAttribute('rel', 'nofollow noindex');
        }
    });
});

search.start();
