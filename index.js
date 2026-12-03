/**
 * Builds a percent-encoded query string for a Panel API GET request.
 *
 * Kirby's own $api.get() assembles its query string by plain concatenation
 * (`key + "=" + value`, joined with "&") without encoding anything, so any
 * value containing "&", "#", "+" or "=" corrupts the request. That silently
 * broke the filtered sections: selecting a filter value such as
 * "Events & Communications" truncated the JSON `active` parameter at the
 * ampersand, the server failed to decode it, and every page was listed as if
 * no filter had been applied.
 *
 * Callers pass the result as part of the path and omit $api.get()'s own query
 * argument, so this encoding is the only one applied.
 *
 * @param {Object} params Query parameters; undefined and null values are skipped.
 * @returns {string} Encoded query string, without the leading "?".
 */
function kbBuildQuery(params) {
  return Object.keys(params)
    .filter(function (key) { return params[key] !== undefined && params[key] !== null; })
    .map(function (key) {
      return encodeURIComponent(key) + '=' + encodeURIComponent(params[key]);
    })
    .join('&');
}

/**
 * A box in a library section's Adjust row (fields/formadjusttext.php and
 * fields/formadjustlines.php): a text or textarea field that, while blank,
 * shows the chosen question's library wording greyed out, with a button that
 * copies it in to be edited. A blank box keeps the library's wording.
 *
 * `library` (question key => part => text) comes from PHP. The fieldset passes
 * the row's values as `formData`, so the box follows the Question select. The
 * part is the field's name (`label`, `options`, `leftlabel`…; Kirby lower-cases
 * field names). A box the chosen question has no such part for is hidden while
 * empty (rows on a text question); with no question chosen, every box shows.
 * Picking another question in the row clears the box.
 *
 * @param {string} base The core field component the box extends, for its props.
 * @param {string} type The k-input type: 'text' or 'textarea'.
 * @returns {Object} The field component.
 */
function kbAdjustBox(base, type) {
  return {
    extends: base,
    props: {
      library: { type: [Object, Array], default: function () { return {}; } },
      formData: { type: Object, default: function () { return {}; } }
    },
    computed: {
      parts: function () {
        var key = (this.formData && this.formData.question) || '';
        if (key === '' || Array.isArray(this.library) || !this.library[key]) {
          return null;
        }
        var parts = {};
        var entry = this.library[key];
        Object.keys(entry).forEach(function (name) { parts[name.toLowerCase()] = entry[name]; });
        return parts;
      },
      part: function () {
        return (this.name || '').toLowerCase();
      },
      libraryText: function () {
        return this.parts && typeof this.parts[this.part] === 'string' ? this.parts[this.part] : '';
      },
      isBlank: function () {
        return String(this.value || '').trim() === '';
      },
      isShown: function () {
        return this.parts === null || this.part in this.parts || !this.isBlank;
      },
      inputType: function () {
        return type;
      },
      selection: function () {
        var data = this.formData || {};
        return { row: data._id || '', question: data.question || '' };
      }
    },
    watch: {
      // Picking another question in the same row clears the box: its text was
      // for the other question. Text typed before any question was picked is
      // kept. Moving to another row (the drawer's arrows) changes the row id
      // too, and leaves that row's boxes as saved.
      selection: function (now, before) {
        var sameRow = now.row !== '' && now.row === before.row;
        if (sameRow && before.question !== '' && now.question !== before.question && !this.isBlank) {
          this.$emit('input', '');
        }
      }
    },
    methods: {
      useLibrary: function () {
        this.$emit('input', this.libraryText);
        this.$nextTick(function () {
          if (this.$refs.input && this.$refs.input.focus) {
            this.$refs.input.focus();
          }
        });
      }
    },
    // Several boxes have the copy button, so its name also says which box it fills.
    template:
      '<k-field v-if="isShown" v-bind="$props" :input="_uid" class="k-formadjust-field">' +
      '  <k-input v-bind="$props" :id="_uid" ref="input" :type="inputType"' +
      '    :buttons="false" :placeholder="libraryText"' +
      '    @input="$emit(\'input\', $event)" />' +
      '  <k-button v-if="isBlank && libraryText !== \'\'" icon="copy" size="xs" variant="filled"' +
      '    class="k-formadjust-field-copy" @click="useLibrary">' +
      '    Edit the library\'s wording<span class="sr-only"> for {{ label || name }}</span></k-button>' +
      '</k-field>' +
      '<div v-else class="k-formadjust-field-hidden" hidden></div>'
  };
}

// Escapes text for the places Kirby renders as HTML, such as dialog text.
function kbEscapeHtml(text) {
  return String(text)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

/**
 * The ordered-list numbering styles offered in the writer's list dropdown
 * (bsbi-web#786). `type` is the HTML <ol type>; null is plain numbers.
 */
const KB_LIST_STYLES = [
  { type: null, label: 'Ordered list' },
  { type: 'a', css: 'lower-alpha', label: 'Ordered list (a, b, c)' },
  { type: 'A', css: 'upper-alpha', label: 'Ordered list (A, B, C)' },
  { type: 'i', css: 'lower-roman', label: 'Ordered list (i, ii, iii)' },
  { type: 'I', css: 'upper-roman', label: 'Ordered list (I, II, III)' }
];

/**
 * The list (bullet or ordered) closest around the selection, as
 * { node, pos }, or null when the selection isn't in a list.
 */
function kbNearestList(state, schema) {
  const $from = state.selection.$from;
  for (let depth = $from.depth; depth > 0; depth--) {
    const node = $from.node(depth);
    if (node.type === schema.nodes.orderedList || node.type === schema.nodes.bulletList) {
      return { node: node, pos: $from.before(depth) };
    }
  }
  return null;
}

panel.plugin('open-foundations/kirby-base', {
  writerMarks: {
    /**
     * Glossary link mark: a book toolbar button that opens a term picker and
     * wraps the selected text in a link to the chosen glossary item page.
     * The schema owns the data-glossary attribute, so it survives the
     * ProseMirror round-trip and marks glossary links as such in stored
     * content (Kirby's Sane\Html allows data-* attributes server-side).
     * Available in every writer-based field (text blocks, list blocks) whose
     * `marks` option is unrestricted or includes `glossaryLink`.
     */
    glossaryLink: {
      get button() {
        return { icon: "book", label: "Glossary" };
      },
      commands() {
        const mark = this;
        return () => {
          // When the selection is already inside a glossary link, recover the
          // linked term from the mark's /@/page/ href so the picker opens with
          // it preselected (the picker's values are page:// uuids).
          const attrs = mark.editor.getMarkAttrs("glossaryLink") || {};
          const currentUuid =
            typeof attrs.href === "string" && attrs.href.startsWith("/@/page/")
              ? "page://" + attrs.href.slice("/@/page/".length)
              : null;
          window.panel.api
            .get("glossary/items")
            .then((response) => {
              if (response.error) {
                throw new Error(response.error);
              }
              const items = response.items || [];
              if (items.length === 0) {
                window.panel.notification.info(
                  "No glossary terms found. Add items to the glossary page first."
                );
                return;
              }
              const selectedUuid = items.some(
                (item) => item.uuid === currentUuid
              )
                ? currentUuid
                : null;
              window.panel.dialog.open({
                component: "k-form-dialog",
                props: {
                  fields: {
                    term: {
                      label: "Glossary term",
                      type: "select",
                      required: true,
                      options: items.map((item) => ({
                        value: item.uuid,
                        text: item.definition
                          ? item.title + " — " + item.definition
                          : item.title
                      }))
                    }
                  },
                  value: { term: selectedUuid },
                  submitButton: {
                    icon: "check",
                    text: selectedUuid
                      ? "Update glossary link"
                      : "Insert glossary link"
                  }
                },
                on: {
                  submit: (value) => {
                    if (value && value.term) {
                      // /@/page/ permalink form: page:// hrefs are stripped by
                      // Kirby's server-side sanitiser on save. update() (not
                      // toggle(), which ignores attributes) applies the mark
                      // with its href, as the built-in link mark does.
                      mark.update({
                        href: "/@/page/" + value.term.replace(/^page:\/\//, "")
                      });
                    }
                    window.panel.dialog.close();
                  }
                }
              });
            })
            .catch((error) => {
              window.panel.notification.error(
                error.message || "Loading glossary terms failed"
              );
            });
        };
      },
      get name() {
        return "glossaryLink";
      },
      get schema() {
        return {
          attrs: {
            href: {}
          },
          inclusive: false,
          parseDOM: [
            {
              // Must outrank the built-in link mark's a[href] rule (default
              // priority 50): with equal priority the built-in rule wins, so
              // glossary anchors load as plain links and lose data-glossary
              // on the next save.
              tag: "a[data-glossary]",
              priority: 60,
              getAttrs: (dom) => ({ href: dom.getAttribute("href") })
            }
          ],
          toDOM: (node) => [
            "a",
            { href: node.attrs.href, "data-glossary": "true" },
            0
          ]
        };
      }
    }
  },
  writerNodes: {
    /**
     * Ordered list with a numbering style (bsbi-web#786). Replaces Kirby's
     * own orderedList node (plugin nodes are added after the built-ins, so the
     * same name wins) and adds a `type` attribute, stored as <ol type="a">.
     * The list dropdown gets one entry per style beside "Bullet list" and
     * "Ordered list", the same way the heading node offers H1-H6.
     *
     * One node type with an attribute, not a node per style: Kirby's
     * convert-between-lists code only recognises bulletList and orderedList,
     * so a separate lettered node would nest a list instead of converting it.
     */
    orderedList: {
      get button() {
        const when = ['listItem', 'bulletList', 'orderedList', 'paragraph'];
        const entries = KB_LIST_STYLES.map(function (style) {
          return {
            id: style.type ? 'orderedList-' + style.type : 'orderedList',
            command: style.type ? 'orderedList_' + style.type : 'orderedList',
            icon: 'list-numbers',
            label: style.label,
            // Matched against the list's own attrs for the dropdown's tick.
            attrs: style.type ? { order: 1, type: style.type } : undefined,
            name: 'orderedList',
            when: when
          };
        });
        entries[entries.length - 1].separator = true;
        return entries;
      },
      commands: function (context) {
        const type = context.type;
        const schema = context.schema;
        const utils = context.utils;
        const commands = {
          // Plain numbers: turns a lettered list back to 1. 2. 3., and
          // otherwise toggles as Kirby's own button does.
          orderedList: function () {
            return function (state, dispatch, view) {
              const list = kbNearestList(state, schema);
              if (list && list.node.type === type && list.node.attrs.type) {
                if (dispatch) {
                  dispatch(state.tr.setNodeMarkup(list.pos, type, Object.assign({}, list.node.attrs, { type: null })));
                }
                return true;
              }
              return utils.toggleList(type, schema.nodes.listItem)(state, dispatch, view);
            };
          }
        };
        KB_LIST_STYLES.forEach(function (style) {
          if (!style.type) {
            return;
          }
          commands['orderedList_' + style.type] = function () {
            return function (state, dispatch, view) {
              const list = kbNearestList(state, schema);
              if (list) {
                // Already a list (bullet or numbered): restyle it in place.
                if (dispatch) {
                  dispatch(state.tr.setNodeMarkup(list.pos, type, Object.assign({ order: 1 }, list.node.type === type ? list.node.attrs : {}, { type: style.type })));
                }
                return true;
              }
              return utils.wrapInList(type, { order: 1, type: style.type })(state, dispatch, view);
            };
          };
        });
        return commands;
      },
      inputRules: function (context) {
        return [context.utils.wrappingInputRule(/^(\d+)\.\s$/, context.type, function (match) {
          return { order: +match[1] };
        }, function (match, node) {
          return node.childCount + node.attrs.order === +match[1];
        })];
      },
      keys: function (context) {
        return { 'Shift-Ctrl-9': context.utils.toggleList(context.type, context.schema.nodes.listItem) };
      },
      get schema() {
        return {
          attrs: { order: { default: 1 }, type: { default: null } },
          content: 'listItem+',
          group: 'block',
          parseDOM: [{
            tag: 'ol',
            getAttrs: function (dom) {
              const style = dom.getAttribute('type');
              return {
                order: dom.hasAttribute('start') ? +dom.getAttribute('start') : 1,
                // Only the allow-listed styles; anything else is plain numbers.
                type: KB_LIST_STYLES.some(function (s) { return s.type && s.type === style; }) ? style : null
              };
            }
          }],
          toDOM: function (node) {
            const attrs = {};
            if (node.attrs.order !== 1) {
              attrs.start = node.attrs.order;
            }
            const style = KB_LIST_STYLES.find(function (s) { return s.type && s.type === node.attrs.type; });
            if (style) {
              attrs.type = style.type;
              // For the Panel's own list CSS (index.css): HTML matches type
              // values case-insensitively, so [type="a"] can't tell a from A.
              attrs['data-list-style'] = style.css;
            }
            return ['ol', attrs, 0];
          }
        };
      }
    }
  },
  fields: {
    // Renders identically to the core users field; all the narrowed
    // full-name search lives in the PHP UserNamePicker behind its api.
    usernamesearch: {
      extends: 'k-users-field'
    },
    // File Archive permanent URL (fields/permanenturl.php): the slug input, with
    // the address it produces shown underneath as a live link and a copy button.
    // `prefix` and `filename` come from PHP; an empty value means the filename.
    permanenturl: {
      extends: 'k-text-field',
      props: {
        prefix: { type: String, default: '' },
        filename: { type: String, default: '' }
      },
      computed: {
        effectiveUrl: function () {
          var slug = (this.value || '').trim();
          return this.prefix + (slug !== '' ? slug : (this.filename || ''));
        }
      },
      methods: {
        copyUrl: function () {
          this.$helper.clipboard.write(this.effectiveUrl);
          this.$panel.notification.success('Permanent URL copied');
        }
      },
      template:
        '<k-field v-bind="$props" :input="_uid" class="k-permanenturl-field">' +
        '  <k-input v-bind="$props" :id="_uid" ref="input" type="text"' +
        '    :before="prefix" :placeholder="filename"' +
        '    @input="$emit(\'input\', $event)" />' +
        '  <div class="k-permanenturl-field-preview">' +
        '    <a :href="effectiveUrl" target="_blank" rel="noopener" class="k-permanenturl-field-link">{{ effectiveUrl }}</a>' +
        '    <k-button icon="copy" size="xs" variant="filled" @click="copyUrl">Copy</k-button>' +
        '  </div>' +
        '</k-field>'
    },
    // A user's stored password (fields/memberpassword.php, bsbi-web#869):
    // masked with a Show button, and an admin-only Reset that sets a new
    // generated password and can email it. The value comes from the `stored`
    // prop (admins only) and is never emitted back to the form: the server
    // keeps what is on disk whatever the form sends.
    memberpassword: {
      props: {
        label: String,
        help: String,
        stored: { type: String, default: '' },
        canReset: { type: Boolean, default: false },
        userId: { type: String, default: '' },
        userEmail: { type: String, default: '' }
      },
      data: function () {
        return {
          current: this.stored,
          shown: false,
          busy: false,
          status: ''
        };
      },
      computed: {
        display: function () {
          if (!this.canReset) return 'Only admins can see this';
          if (this.current === '') return 'No password recorded';
          return this.shown ? this.current : '••••••••••••';
        }
      },
      methods: {
        toggle: function () {
          this.shown = !this.shown;
        },
        confirmReset: function () {
          var field = this;
          // Kirby renders dialog text and toggle text as HTML, so the address
          // is escaped. With no address there is nothing to email to.
          var email = kbEscapeHtml(this.userEmail);
          var fields = {};
          if (this.userEmail !== '') {
            fields.notify = {
              type: 'toggle',
              label: 'Email',
              text: 'Email the new password to ' + email
            };
          }
          this.$panel.dialog.open({
            component: 'k-form-dialog',
            props: {
              text: 'This replaces the password for ' + (email !== '' ? email : 'this user') + '. They will need the new one to log in.',
              fields: fields,
              value: { notify: false },
              submitButton: { text: 'Reset password', icon: 'refresh', theme: 'negative' }
            },
            on: {
              submit: function (value) {
                field.$panel.dialog.close();
                field.reset(value && value.notify === true);
              }
            }
          });
        },
        reset: function (notify) {
          var field = this;
          this.busy = true;
          this.status = 'Resetting the password…';
          this.$api.post('kirby-base/users/' + encodeURIComponent(this.userId) + '/reset-password', { notify: notify })
            .then(function (result) {
              field.current = result.password;
              field.shown = true;
              if (!notify) {
                field.status = 'Password reset. Give the new password to the member.';
              } else if (result.emailed) {
                field.status = 'Password reset and emailed to ' + field.userEmail + '.';
              } else {
                field.status = 'Password reset, but the email could not be sent. Give the new password to the member.';
              }
            })
            .catch(function (error) {
              field.status = 'The password was not reset: ' + ((error && error.message) || 'unknown error');
            })
            .finally(function () {
              field.busy = false;
            });
        }
      },
      template:
        '<k-field :label="label" :help="help" class="k-memberpassword-field">' +
        '  <div class="k-memberpassword-field-row">' +
        '    <code class="k-memberpassword-field-value">{{ display }}</code>' +
        '    <template v-if="canReset">' +
        // A toggle keeps one label and icon; aria-pressed carries the state, and
        // index.css draws a ring round it when pressed.
        // A plain <button> styled as k-button: k-button doesn't pass aria-pressed on.
        '      <button v-if="current !== \'\'" type="button" class="k-button" data-size="sm" data-variant="filled"' +
        '        data-has-icon="true" data-has-text="true" :aria-pressed="shown ? \'true\' : \'false\'" @click="toggle">' +
        '        <span class="k-button-icon"><k-icon type="preview" /></span>' +
        '        <span class="k-button-text">Show password</span>' +
        '      </button>' +
        '      <k-button size="sm" variant="filled" theme="negative" icon="refresh" :disabled="busy" @click="confirmReset">Reset password</k-button>' +
        '    </template>' +
        '  </div>' +
        '  <p class="k-memberpassword-field-status" role="status" aria-live="polite">{{ status }}</p>' +
        '</k-field>'
    },
    formadjusttext: kbAdjustBox('k-text-field', 'text'),
    formadjustlines: kbAdjustBox('k-textarea-field', 'textarea'),
    maplocation: {
      props: {
        value: {
          type: [Object, String],
          default: function () { return null; }
        }
      },

      data: function () {
        return {
          lat: '',
          lon: '',
          zoom: 13,
          geocodeQuery: '',
          geocodeResults: [],
          geocodeError: '',
          isGeocoding: false,
          hoveredGeoIndex: -1,
          map: null,
          mapMarker: null,
          mapId: 'bsbi-maploc-' + Math.random().toString(36).substr(2, 9)
        };
      },

      computed: {
        hasCoords: function () {
          var lat = parseFloat(this.lat);
          var lon = parseFloat(this.lon);
          return !isNaN(lat) && !isNaN(lon) && this.lat !== '' && this.lon !== '';
        },
        displayCoords: function () {
          if (!this.hasCoords) return 'No location set';
          return parseFloat(this.lat).toFixed(6) + ', ' + parseFloat(this.lon).toFixed(6);
        }
      },

      watch: {
        value: {
          immediate: true,
          handler: function (val) {
            var lat = '', lon = '', zoom = 13;
            if (val && typeof val === 'object') {
              lat  = val.lat  !== undefined ? String(val.lat)  : '';
              lon  = val.lon  !== undefined ? String(val.lon)  : '';
              zoom = val.zoom || 13;
            } else if (typeof val === 'string' && val.trim() !== '') {
              // Fallback: parse raw YAML string (locator plugin stores this format)
              val.split('\n').forEach(function (line) {
                var colon = line.indexOf(':');
                if (colon > 0) {
                  var key = line.substring(0, colon).trim();
                  var value = line.substring(colon + 1).trim();
                  if (key === 'lat') lat = value;
                  else if (key === 'lon') lon = value;
                  else if (key === 'zoom') zoom = parseInt(value) || 13;
                }
              });
            }
            this.lat = lat; this.lon = lon; this.zoom = zoom;
            this.syncMapToCoords();
          }
        }
      },

      mounted: function () {
        var self = this;
        self.ensureLeaflet().then(function () {
          self.initMap();
        });
      },

      beforeDestroy: function () {
        this.destroyMap();
      },

      methods: {
        ensureLeaflet: function () {
          if (typeof window.L !== 'undefined') {
            return Promise.resolve();
          }
          return new Promise(function (resolve, reject) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css';
            document.head.appendChild(link);
            var script = document.createElement('script');
            script.src = 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js';
            script.onload = resolve;
            script.onerror = reject;
            document.head.appendChild(script);
          });
        },

        initMap: function () {
          var self = this;
          var el = document.getElementById(self.mapId);
          if (!el || typeof L === 'undefined') return;
          self.destroyMap();
          var lat = parseFloat(self.lat);
          var lon = parseFloat(self.lon);
          var hasCoords = !isNaN(lat) && !isNaN(lon) && self.lat !== '' && self.lon !== '';
          self.map = L.map(el).setView(
            hasCoords ? [lat, lon] : [54.5, -4],
            hasCoords ? (self.zoom || 13) : 5
          );
          var osm = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
            maxZoom: 19,
            // The Panel sets <meta name="referrer" content="same-origin">, so
            // tiles went without a Referer and OSM's tile policy blocked them
            // ("Access blocked"). Send just our origin for the tiles.
            referrerPolicy: 'strict-origin-when-cross-origin'
          });
          var satellite = L.tileLayer(
            'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
            { attribution: 'Tiles &copy; Esri', maxZoom: 18, referrerPolicy: 'strict-origin-when-cross-origin' }
          );
          osm.addTo(self.map);
          L.control.layers({ 'Map': osm, 'Satellite': satellite }).addTo(self.map);
          if (!document.getElementById('bsbi-leaflet-layers-fix')) {
            var style = document.createElement('style');
            style.id = 'bsbi-leaflet-layers-fix';
            style.textContent = '.leaflet-control-layers-toggle{background-image:none!important;}.leaflet-control-layers-toggle::before{content:"☰";font-size:20px;line-height:36px;display:block;text-align:center;color:#333;}';
            document.head.appendChild(style);
          }
          if (hasCoords) {
            self.addDraggableMarker(lat, lon);
          }
          self.map.on('click', function (e) {
            self.lat  = e.latlng.lat.toFixed(7);
            self.lon  = e.latlng.lng.toFixed(7);
            self.zoom = self.map.getZoom();
            if (self.mapMarker) {
              self.mapMarker.setLatLng(e.latlng);
            } else {
              self.addDraggableMarker(e.latlng.lat, e.latlng.lng);
            }
            self.emitValue();
          });
          self.map.on('zoomend', function () {
            self.zoom = self.map.getZoom();
            if (self.hasCoords) { self.emitValue(); }
          });
          setTimeout(function () {
            if (self.map) { self.map.invalidateSize(); }
          }, 100);
        },

        destroyMap: function () {
          if (this.map) {
            this.map.remove();
            this.map = null;
            this.mapMarker = null;
          }
        },

        markerIcon: function () {
          return L.divIcon({
            className: '',
            html: '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="36" viewBox="0 0 24 36"><path d="M12 0C5.373 0 0 5.373 0 12c0 9 12 24 12 24S24 21 24 12C24 5.373 18.627 0 12 0z" fill="#2563eb" stroke="#1d4ed8" stroke-width="1"/><circle cx="12" cy="12" r="5" fill="white"/></svg>',
            iconSize: [24, 36],
            iconAnchor: [12, 36],
            popupAnchor: [0, -36]
          });
        },

        addDraggableMarker: function (lat, lon) {
          var self = this;
          if (!self.map) return;
          self.mapMarker = L.marker([lat, lon], { draggable: true, icon: self.markerIcon() }).addTo(self.map);
          self.mapMarker.on('dragend', function () {
            var pos = self.mapMarker.getLatLng();
            self.lat = pos.lat.toFixed(7);
            self.lon = pos.lng.toFixed(7);
            self.emitValue();
          });
        },

        syncMapToCoords: function () {
          if (!this.map) return;
          var lat = parseFloat(this.lat);
          var lon = parseFloat(this.lon);
          if (isNaN(lat) || isNaN(lon) || this.lat === '' || this.lon === '') return;
          if (this.mapMarker) {
            this.mapMarker.setLatLng([lat, lon]);
          } else {
            this.addDraggableMarker(lat, lon);
          }
          this.map.setView([lat, lon], this.zoom || this.map.getZoom() || 13);
        },

        geocode: function () {
          var self = this;
          if (!self.geocodeQuery) return;
          self.isGeocoding    = true;
          self.geocodeError   = '';
          self.geocodeResults = [];
          var url = 'https://nominatim.openstreetmap.org/search' +
            '?q=' + encodeURIComponent(self.geocodeQuery) +
            '&format=json&limit=5&addressdetails=0';
          // Nominatim's usage policy also wants a Referer, which the Panel's
          // same-origin policy would otherwise strip.
          fetch(url, { headers: { 'Accept': 'application/json' }, referrerPolicy: 'strict-origin-when-cross-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
              self.geocodeResults = (data || []).map(function (item) {
                return {
                  lat:         String(item.lat          || ''),
                  lon:         String(item.lon          || ''),
                  displayName: String(item.display_name || '')
                };
              });
              self.isGeocoding = false;
              if (self.geocodeResults.length === 0) {
                self.geocodeError = 'No results found. Try a more specific address.';
              }
            })
            .catch(function () {
              self.isGeocoding  = false;
              self.geocodeError = 'Geocoding failed.';
            });
        },

        selectGeocode: function (result) {
          this.lat  = result.lat;
          this.lon  = result.lon;
          this.zoom = 13;
          this.geocodeResults = [];
          this.geocodeError   = '';
          this.geocodeQuery   = '';
          if (this.map) {
            var lat = parseFloat(result.lat);
            var lon = parseFloat(result.lon);
            this.map.setView([lat, lon], 13);
            if (this.mapMarker) {
              this.mapMarker.setLatLng([lat, lon]);
            } else {
              this.addDraggableMarker(lat, lon);
            }
          }
          this.emitValue();
        },

        clearLocation: function () {
          this.lat  = '';
          this.lon  = '';
          this.zoom = 13;
          if (this.mapMarker) {
            this.mapMarker.remove();
            this.mapMarker = null;
          }
          this.$emit('input', null);
        },

        emitValue: function () {
          var lat = parseFloat(this.lat);
          var lon = parseFloat(this.lon);
          if (isNaN(lat) || isNaN(lon)) {
            this.$emit('input', null);
            return;
          }
          this.$emit('input', { lat: lat, lon: lon, zoom: this.zoom || 13 });
        }
      },

      template: `
        <div>

          <!-- Coordinates display + clear -->
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:0.5rem;font-size:0.85em;color:var(--color-text-dimmed);">
            <span>{{ displayCoords }}</span>
            <k-button v-if="hasCoords" icon="cancel" size="xs" title="Clear location" @click="clearLocation" />
          </div>

          <!-- Geocode search -->
          <div style="display:flex;gap:0.5rem;align-items:center;margin-bottom:0.25rem;">
            <div class="k-input" style="flex:1;display:flex;align-items:center;padding:0 0.5rem;">
              <k-icon type="search" style="flex-shrink:0;margin-right:0.4rem;" />
              <input
                type="text"
                placeholder="Search for a location…"
                :value="geocodeQuery"
                @input="geocodeQuery = $event.target.value"
                @keydown.enter.prevent="geocode"
                style="flex:1;border:none;background:transparent;outline:none;padding:0.425em 0;font:inherit;"
              />
              <k-icon v-if="isGeocoding" type="loader" style="flex-shrink:0;" />
            </div>
            <k-button
              icon="search"
              size="sm"
              :disabled="isGeocoding || !geocodeQuery"
              @click="geocode"
            />
          </div>

          <!-- Geocode results -->
          <ul v-if="geocodeResults.length > 0" style="list-style:none;margin:0 0 0.5rem;padding:0;border:1px solid #cbd5e1;border-radius:4px;background:#fff;box-shadow:0 2px 8px rgba(0,0,0,0.12);overflow:hidden;">
            <li
              v-for="(result, index) in geocodeResults"
              :key="result.lat + result.lon"
              :style="{padding:'0.6rem 0.75rem',cursor:'pointer',borderBottom:index<geocodeResults.length-1?'1px solid #e2e8f0':'none',background:hoveredGeoIndex===index?'#f1f5f9':'#fff'}"
              @click="selectGeocode(result)"
              @mouseover="hoveredGeoIndex = index"
              @mouseleave="hoveredGeoIndex = -1"
            >
              {{ result.displayName }}
              <small style="opacity:0.6;margin-left:0.5rem;font-size:0.8em">{{ result.lat }}, {{ result.lon }}</small>
            </li>
          </ul>
          <p v-if="geocodeError" style="color:var(--color-negative);font-size:0.85em;margin:0 0 0.5rem">{{ geocodeError }}</p>

          <!-- Map -->
          <div :id="mapId" style="height:300px;border-radius:4px;border:1px solid #cbd5e1;overflow:hidden;"></div>
          <p style="font-size:0.75em;color:#64748b;margin-top:0.25rem">Click the map or drag the marker to set the exact position</p>

        </div>
      `
    }
  },

  sections: {
    // A page's own Fathom figures, on its Stats tab (bsbi-web #1021). The Panel
    // creates a section only when its tab is shown, so Fathom is asked only then.
    pagestats: {
      data: function () {
        return { stats: null, loading: true, status: '' };
      },
      created: function () {
        this.fetch(false);
      },
      computed: {
        headline: function () {
          return this.$t('kirby-base.pagestats.headline', null, 'Visits to this page');
        }
      },
      methods: {
        n: function (value) {
          return Number(value || 0).toLocaleString('en-GB');
        },
        fetch: async function (refresh) {
          this.loading = true;
          this.status = 'Loading figures';
          try {
            const response = refresh
              ? await this.$api.get(this.parent + '/sections/' + this.name, { refresh: '1' })
              : await this.load();
            this.stats = response.stats;
            this.status = refresh ? 'Figures updated' : 'Figures loaded';
          } catch (error) {
            this.stats = { state: 'error', message: String((error && error.message) || error), languages: [] };
            this.status = 'Figures could not be loaded';
          } finally {
            this.loading = false;
          }
        }
      },
      template: `
        <k-section class="k-pagestats-section" :headline="headline">
          <p class="sr-only" aria-live="polite">{{ status }}</p>
          <p v-if="!stats" class="k-site-stats-dim">Loading figures…</p>
          <k-box
            v-else-if="stats.state !== 'ready'"
            :theme="stats.state === 'error' ? 'negative' : 'info'"
            :text="stats.message"
          />
          <template v-else>
            <div v-for="language in stats.languages" :key="language.code" class="k-site-stats-card k-pagestats-language">
              <div class="k-site-stats-table-wrap">
                <table class="k-site-stats-table">
                  <caption class="k-pagestats-caption">
                    <span v-if="language.name">{{ language.name }}: </span><code>{{ language.path }}</code>
                  </caption>
                  <thead>
                    <tr>
                      <th scope="col">Period</th>
                      <th scope="col" class="is-num">Visitors</th>
                      <th scope="col" class="is-num">Page views</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="period in language.periods" :key="period.label">
                      <th scope="row">{{ period.label }}</th>
                      <td class="is-num">
                        <template v-if="period.visitors !== null">{{ n(period.visitors) }}</template>
                        <template v-else><span aria-hidden="true">—</span><span class="sr-only">not counted for a year</span></template>
                      </td>
                      <td class="is-num">{{ n(period.pageviews) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
            <p class="k-site-stats-help">
              Only this page's current address is counted: visits from before it was moved or renamed aren't included.
              A year's visitors aren't shown, because someone who visits in different months would be counted more than once.
            </p>
            <div class="k-pagestats-footer">
              <span class="k-site-stats-dim">Updated {{ stats.updated }}</span>
              <k-button icon="refresh" size="sm" variant="filled" :disabled="loading" text="Refresh" @click="fetch(true)" />
              <k-button v-if="stats.fathomUrl" icon="open" size="sm" :link="stats.fathomUrl" target="_blank" text="Open the Fathom dashboard" />
            </div>
          </template>
        </k-section>
      `
    },
    filearchivelinks: {
      data: function () {
        return {
          headline: null,
          emptyText: 'No pages link to this file.',
          indexReady: true,
          links: []
        }
      },
      created: async function () {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.emptyText = response.emptyText || this.emptyText;
          this.indexReady = response.indexReady;
          this.links = response.links || [];
        } catch (error) {
          console.error('Failed to load file archive links:', error);
        }
      },
      template: `
        <section class="k-section k-filearchivelinks-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <k-empty v-if="!indexReady" icon="search">
            File-link index not yet built. An administrator can build it from the Indexes panel.
          </k-empty>

          <k-empty v-else-if="links.length === 0" icon="check">
            {{ emptyText }}
          </k-empty>

          <ul v-else class="k-filearchivelinks-list" style="list-style: none; padding: 0; margin: 0.5rem 0 0;">
            <li
              v-for="link in links"
              :key="link.pageId"
              style="display: flex; align-items: center; gap: 0.5rem; padding: 0.5rem 0.75rem; border-bottom: 1px solid var(--color-border);"
            >
              <k-link
                :to="link.panelUrl"
                style="font-weight: 500; flex: 1;"
              >{{ link.title }}</k-link>
              <a
                v-if="link.url"
                :href="link.url"
                target="_blank"
                rel="noopener"
                style="color: var(--color-text-dimmed); font-size: 0.8rem;"
              >view</a>
              <span
                v-if="link.linkTypes && link.linkTypes.indexOf('permanent_url') !== -1"
                style="font-size: 0.7rem; color: var(--color-text-dimmed); border: 1px solid var(--color-border); border-radius: var(--rounded); padding: 0.05rem 0.35rem;"
                title="Linked via a hard-coded permanent URL"
              >permanent URL</span>
              <span
                v-if="link.linkTypes && link.linkTypes.indexOf('file_link') !== -1"
                style="font-size: 0.7rem; color: var(--color-text-dimmed); border: 1px solid var(--color-border); border-radius: var(--rounded); padding: 0.05rem 0.35rem;"
                title="Wrapped by a file-link page that gives this file a permanent URL"
              >file link</span>
            </li>
          </ul>
        </section>
      `
    },
    /**
     * The logged-in user's own shortcuts (kirby-base#75; sections/myshortcuts.php).
     * Move up / Move down / Remove are real buttons, so it all works from the
     * keyboard; focus stays with the row after a move and goes to the next row
     * (or the heading) after a remove. One persistent live region announces
     * each change.
     */
    myshortcuts: {
      data: function () {
        return { headline: null, shortcuts: [], busy: false, status: '' };
      },
      created: async function () {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.shortcuts = response.shortcuts || [];
        } catch (error) {
          console.error('Failed to load shortcuts:', error);
        }
      },
      methods: {
        label: function (key, shortcut, fallback) {
          return this.$t('kirby-base.shortcuts.' + key, { title: shortcut.title }, fallback.replace('{title}', shortcut.title));
        },
        focusControl: function (uuid, action) {
          this.$nextTick(function () {
            // k-button doesn't pass data-* attributes on, so the row carries
            // the uuid and each button a class naming its action.
            const row = uuid ? this.$el.querySelector('li[data-shortcut="' + CSS.escape(uuid) + '"]') : null;
            let target = row ? row.querySelector('.k-myshortcuts-' + action) : null;
            if (target && (target.disabled || target.getAttribute('aria-disabled') === 'true')) {
              target = row.querySelector('.k-myshortcuts-remove');
            }
            (target || this.$refs.heading).focus();
          }.bind(this));
        },
        step: async function (shortcut, direction) {
          if (this.busy) { return; }
          this.busy = true;
          try {
            const response = await this.$api.post('kirby-base/shortcuts/step', { uuid: shortcut.uuid, direction: direction });
            this.shortcuts = response.shortcuts || [];
            this.status = direction < 0
              ? this.label('movedUp', shortcut, '{title} moved up')
              : this.label('movedDown', shortcut, '{title} moved down');
          } catch (error) {
            this.$panel.notification.error(error);
          } finally {
            this.busy = false;
            this.focusControl(shortcut.uuid, direction < 0 ? 'up' : 'down');
          }
        },
        remove: async function (shortcut, index) {
          if (this.busy) { return; }
          this.busy = true;
          try {
            const response = await this.$api.post('kirby-base/shortcuts/remove', { uuid: shortcut.uuid });
            this.shortcuts = response.shortcuts || [];
            this.status = this.label('removed', shortcut, '{title} removed from your shortcuts');
            const next = this.shortcuts[index] || this.shortcuts[index - 1] || null;
            this.focusControl(next ? next.uuid : null, 'remove');
          } catch (error) {
            this.$panel.notification.error(error);
          } finally {
            this.busy = false;
          }
        }
      },
      template: `
        <section class="k-section k-myshortcuts-section">
          <header class="k-section-header">
            <h2 class="k-label k-section-label" ref="heading" tabindex="-1"><span class="k-label-text">{{ headline }}</span></h2>
          </header>
          <p v-if="shortcuts.length === 0" class="k-myshortcuts-empty">
            {{ $t('kirby-base.shortcuts.empty', null, 'Use “Add to my shortcuts” at the top of any page to add it here.') }}
          </p>
          <ul v-else role="list" class="k-myshortcuts-list">
            <li v-for="(shortcut, index) in shortcuts" :key="shortcut.uuid" :data-shortcut="shortcut.uuid" class="k-myshortcuts-item">
              <k-link :to="shortcut.url" class="k-myshortcuts-link">
                <span class="k-myshortcuts-icon" aria-hidden="true"><k-icon :type="shortcut.icon" /></span>
                <span class="k-myshortcuts-title">{{ shortcut.title }}</span>
              </k-link>
              <span class="k-myshortcuts-actions">
                <k-button
                  icon="angle-up"
                  size="xs"
                  :disabled="busy || index === 0"
                  :title="label('moveUp', shortcut, 'Move {title} up')"
                  :aria-label="label('moveUp', shortcut, 'Move {title} up')"
                  class="k-myshortcuts-up"
                  @click="step(shortcut, -1)"
                />
                <k-button
                  icon="angle-down"
                  size="xs"
                  :disabled="busy || index === shortcuts.length - 1"
                  :title="label('moveDown', shortcut, 'Move {title} down')"
                  :aria-label="label('moveDown', shortcut, 'Move {title} down')"
                  class="k-myshortcuts-down"
                  @click="step(shortcut, 1)"
                />
                <k-button
                  icon="trash"
                  size="xs"
                  :disabled="busy"
                  :title="label('removeOne', shortcut, 'Remove {title} from your shortcuts')"
                  :aria-label="label('removeOne', shortcut, 'Remove {title} from your shortcuts')"
                  class="k-myshortcuts-remove"
                  @click="remove(shortcut, index)"
                />
              </span>
            </li>
          </ul>
          <p class="sr-only" aria-live="polite">{{ status }}</p>
        </section>
      `
    },
    quicklinks: {
      data: function () {
        return {
          headline: null, // Stores the 'headline' prop from PHP
          links: [],      // Stores the 'links' array from PHP
        }
      },
      created: async function() {
        // The load() method fetches all data returned by the PHP file
        try {
          const response = await this.load(); // Fetches data from PHP endpoint

          this.headline = response.headline;
          this.links = response.links; // Assigns the Array(links)
        } catch (error) {
          console.error("Failed to load quicklinks section:", error);
        }
      },
      template: `
        <section class="k-section k-quicklinks-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <k-list v-if="links.length > 0">
            <k-list-item
              v-for="link in links"
              :key="link.url"
              :text="link.text"
              :info="link.info"
              :link="link.url"
              :target="'_self'"
            />
          </k-list>

          <k-empty
            v-else
            icon="link"
          >
            No quick links have been configured yet.
          </k-empty>

        </section>
      `
    },

    formanalysis: {
      data: function () {
        return {
          headline: 'Analysis',
          types: [],
          type: '',
          form: '',
          pageId: '',
          about: '',
          aboutFixed: '',
          from: '',
          to: '',
          result: null,
          loading: false,
          status: '',
          open: {}
        }
      },
      created: async function () {
        try {
          const response = await this.load();
          this.headline = response.headline || this.headline;
          this.types = response.formTypes || [];
          // On a form's own page, the analysis is fixed to that form.
          this.pageId = response.pageId || '';
          this.form = this.pageId;
          // On a page feedback is about (e.g. an event), fixed to that page.
          this.aboutFixed = response.about || '';
          this.about = this.aboutFixed;
        } catch (error) {
          console.error('Failed to load the analysis section:', error);
        }
        const asked = new URLSearchParams(window.location.search).get('type');
        const known = this.types.map(function (t) { return t.type; });
        this.type = asked && known.indexOf(asked) !== -1 ? asked : (known[0] || '');
        if (this.type) {
          this.fetch(false);
        } else {
          this.status = this.aboutFixed ? 'No feedback about this page yet.' : (this.pageId ? 'This form has no responses to analyse yet.' : 'No responses to analyse yet.');
        }
      },
      methods: {
        fetch: async function (refresh) {
          if (!this.type) return;
          this.loading = true;
          this.status = 'Loading the analysis…';
          const query = { type: this.type };
          if (this.form) query.form = this.form;
          if (this.about) query.about = this.about;
          if (this.from) query.from = this.from;
          if (this.to) query.to = this.to;
          if (refresh) query.refresh = '1';
          try {
            this.result = await this.$api.get('forms/analysis', query);
            this.open = {};
            this.status = 'Showing ' + this.result.total + ' responses of ' + this.type
              + (this.aboutFixed ? ' about this page' : (this.pageId ? ' on this form' : (this.form ? ', one form' : '')))
              + (this.about && !this.aboutFixed ? ', about one page' : '') + '.';
          } catch (error) {
            this.status = this.aboutFixed
              ? 'The feedback about this page isn\'t available to you, or could not be loaded.'
              : 'The analysis could not be loaded.';
            console.error('Failed to load the analysis:', error);
          }
          this.loading = false;
        },
        changeType: function () {
          this.form = this.pageId;
          this.about = this.aboutFixed;
          this.fetch(false);
        },
        toggle: function (key) {
          this.open = Object.assign({}, this.open, { [key]: !this.open[key] });
        },
        // An element id safe in every browser (column ids are "c:key").
        uid: function (name) {
          return 'fa-' + this._uid + '-' + String(name).replace(/[^A-Za-z0-9_-]/g, '-');
        },
        count: function (value) {
          return value === null ? 'fewer than 5' : String(value);
        },
        withPercent: function (option) {
          return option.count === null ? 'fewer than 5' : option.count + ' (' + option.percent + '%)';
        },
        // How many answers fall in hidden (small) counts: shown as one grey part
        // of the chart, so the shown counts keep their true share. Their total
        // is no secret (answered minus the counts shown); each count still is.
        hiddenTotal: function (counts, answered) {
          let shown = 0, anyHidden = false;
          counts.forEach(function (c) { if (c === null) { anyHidden = true; } else { shown += c; } });
          return anyHidden ? Math.max(0, answered - shown) : 0;
        },
        biggest: function (options) {
          let best = null;
          options.forEach(function (o) { if (o.count !== null && (best === null || o.count > best.count)) best = o; });
          return best;
        },
        summary: function (q) {
          if (q.chart === 'donut' || q.chart === 'bars') {
            const best = this.biggest(q.options);
            return q.label + ': ' + q.options.length + ' options' + (best && best.count > 0 ? '; most chosen: ' + best.label + ', ' + best.count + ' of ' + q.answered : '') + '.';
          }
          if (q.chart === 'columns') {
            return q.label + ': answers from ' + q.points[0].value + ' to ' + q.points[q.points.length - 1].value + (q.mean !== null ? '; mean ' + q.mean + ', median ' + q.median : '') + '.';
          }
          if (q.chart === 'stacked') {
            return q.label + ': ' + q.rows.length + ' rows, each answered with one of ' + q.columns.join(', ') + '.';
          }
          return q.label;
        },
        barWidth: function (option, options) {
          let max = 0;
          options.forEach(function (o) { if (o.count !== null && o.count > max) max = o.count; });
          return option.count === null || max === 0 ? 0 : Math.max(1, Math.round(option.count * 100 / max));
        },
        donut: function (options, answered) {
          const hidden = this.hiddenTotal(options.map(function (o) { return o.count; }), answered);
          if (hidden > 0) {
            options = options.concat([{ label: 'Hidden (counts under 5)', count: hidden, percent: null, hidden: true }]);
          }
          const total = options.reduce(function (sum, o) { return sum + (o.count || 0); }, 0);
          const cx = 60, cy = 60, R = 56, r = 34, gap = options.filter(function (o) { return o.count; }).length > 1 ? 0.03 : 0;
          let angle = -Math.PI / 2;
          const slices = [];
          options.forEach(function (o, i) {
            if (!o.count || total === 0) return;
            const sweep = o.count / total * Math.PI * 2;
            const a0 = angle + gap / 2, a1 = angle + sweep - gap / 2;
            const mid = angle + sweep / 2, rm = (R + r) / 2;
            // Its percentage on the slice, where there's room (8% or more).
            const showLabel = o.count / total >= 0.08 && (o.percent !== null || o.hidden);
            const lx = (cx + rm * Math.cos(mid)).toFixed(2), ly = (cy + rm * Math.sin(mid)).toFixed(2);
            angle += sweep;
            if (sweep >= Math.PI * 2 - 0.0001) {
              slices.push({ i: i, label: o.label, hidden: !!o.hidden, text: o.hidden ? 'hidden' : o.percent + '%', full: true, showLabel: true, lx: cx, ly: cy - rm });
              return;
            }
            const large = a1 - a0 > Math.PI ? 1 : 0;
            const p = function (rad, a) { return (cx + rad * Math.cos(a)).toFixed(2) + ' ' + (cy + rad * Math.sin(a)).toFixed(2); };
            slices.push({
              i: i,
              label: o.label,
              hidden: !!o.hidden,
              text: o.hidden ? 'hidden' : o.percent + '%',
              showLabel: showLabel,
              lx: lx,
              ly: ly,
              d: 'M ' + p(R, a0) + ' A ' + R + ' ' + R + ' 0 ' + large + ' 1 ' + p(R, a1) + ' L ' + p(r, a1) + ' A ' + r + ' ' + r + ' 0 ' + large + ' 0 ' + p(r, a0) + ' Z'
            });
          });
          return slices;
        },
        columns: function (points) {
          let max = 0;
          points.forEach(function (p) { if (p.count !== null && p.count > max) max = p.count; });
          const width = 36, height = 90;
          return points.map(function (p, i) {
            const h = p.count === null || max === 0 ? 0 : Math.max(p.count > 0 ? 2 : 0, Math.round(p.count / max * height));
            return { x: i * width + 6, w: width - 12, h: h, y: 16 + height - h, label: p.label, value: p.value, count: p.count };
          });
        },
        months: function (perMonth) {
          return perMonth.map(function (m) { return { label: m.month, value: m.month, count: m.count }; });
        }
      },
      template: `
        <section class="k-section k-formanalysis-section k-fa">
          <component is="style">
            .k-fa { --fa-1:#2a78d6; --fa-2:#eb6834; --fa-3:#1baf7a; --fa-4:#eda100; --fa-5:#e87ba4; --fa-hidden:#85847f; --fa-ink: var(--color-text); --fa-muted: var(--color-text-dimmed); --fa-track: var(--color-gray-200, #e5e5e5); --fa-gap: var(--color-background, #fff); }
            @media (prefers-color-scheme: dark) { :root:not([data-theme="light"]) .k-fa { --fa-1:#3987e5; --fa-2:#d95926; --fa-3:#199e70; --fa-4:#c98500; --fa-5:#d55181; --fa-hidden:#85847f; --fa-track: var(--color-gray-800, #333); } }
            :root[data-theme="dark"] .k-fa { --fa-1:#3987e5; --fa-2:#d95926; --fa-3:#199e70; --fa-4:#c98500; --fa-5:#d55181; --fa-hidden:#85847f; --fa-track: var(--color-gray-800, #333); }
            .k-fa .fa-s1 { background-color: var(--fa-1); }
            .k-fa .fa-s2 { background-color: var(--fa-2); }
            .k-fa .fa-s3 { background-color: var(--fa-3); }
            .k-fa .fa-s4 { background-color: var(--fa-4); }
            .k-fa .fa-s5 { background-color: var(--fa-5); }
            .k-fa .fa-hidden { background-color: var(--fa-hidden); }
            .k-fa .fa-on-mark { color: #111; font-size: 0.7rem; font-weight: 600; line-height: 1rem; text-align: center; overflow: hidden; white-space: nowrap; }
            .k-fa .fa-swatch { display:inline-block; width:0.9rem; height:0.9rem; border-radius:3px; vertical-align:middle; margin-right:0.4rem; }
            .k-fa table.fa-table { border-collapse: collapse; margin-top: 0.5rem; font-size: 0.8rem; }
            .k-fa table.fa-table th, .k-fa table.fa-table td { border-bottom: 1px solid var(--color-border); padding: 0.3rem 0.6rem; text-align: left; }
            .k-fa table.fa-table td.num { text-align: right; }
            .k-fa .fa-question { border-top: 1px solid var(--color-border); padding: 1rem 0; }
            .k-fa .fa-link { background: none; border: none; padding: 0.3rem 0; min-height: 24px; color: var(--color-text); text-decoration: underline; cursor: pointer; font-size: 0.8rem; }
            .k-fa .fa-link:focus-visible { outline: 2px solid var(--color-focus, #2563eb); outline-offset: 2px; border-radius: 2px; }
          </component>

          <header class="k-section-header" style="display:flex; flex-wrap:wrap; gap:0.75rem 1rem; align-items:flex-end;">
            <div v-if="(!pageId && !aboutFixed) || types.length > 1" style="display:flex; flex-direction:column; font-size:0.8rem;">
              <!-- On a form's or subject's own page, only when it has more than one kind of response (e.g. its EDI copies). -->
              <label :for="uid('type')">{{ pageId || aboutFixed ? 'Responses' : 'Form type' }}</label>
              <select :id="uid('type')" v-model="type" @change="changeType" style="font-size:0.875rem; padding:0.3rem;">
                <option v-for="t in types" :key="t.type" :value="t.type">{{ t.type }} ({{ t.count }})</option>
              </select>
            </div>
            <div v-if="!aboutFixed && result && result.subjects && result.subjects.length > 0" style="display:flex; flex-direction:column; font-size:0.8rem;">
              <label :for="uid('about')">About</label>
              <select :id="uid('about')" v-model="about" @change="fetch(false)" style="font-size:0.875rem; padding:0.3rem; max-width:22rem;">
                <option value="">All</option>
                <option v-for="s in result.subjects" :key="s.id" :value="s.id">{{ s.title }}</option>
              </select>
            </div>
            <div v-if="!pageId && !aboutFixed" style="display:flex; flex-direction:column; font-size:0.8rem;">
              <label :for="uid('form')">Form</label>
              <select :id="uid('form')" v-model="form" @change="fetch(false)" style="font-size:0.875rem; padding:0.3rem; max-width:22rem;">
                <option value="">All forms of this type</option>
                <option v-for="f in (result ? result.forms : [])" :key="f.id" :value="f.id">{{ f.title }}</option>
              </select>
            </div>
            <div style="display:flex; flex-direction:column; font-size:0.8rem;">
              <label :for="uid('from')">From</label>
              <input :id="uid('from')" type="date" v-model="from" @change="fetch(false)" style="font-size:0.875rem; padding:0.25rem;">
            </div>
            <div style="display:flex; flex-direction:column; font-size:0.8rem;">
              <label :for="uid('to')">To</label>
              <input :id="uid('to')" type="date" v-model="to" @change="fetch(false)" style="font-size:0.875rem; padding:0.25rem;">
            </div>
            <k-button icon="refresh" variant="filled" size="sm" :disabled="loading || !type" @click="fetch(true)">Refresh</k-button>
          </header>

          <div role="status" aria-live="polite" style="font-size:0.8rem; color:var(--fa-muted); margin:0.5rem 0;">{{ status }}</div>

          <div v-if="result && result.total > 0">
            <div class="fa-question" style="border-top:none;">
              <h2 style="font-size:1rem; font-weight:600;">{{ result.total }} responses<span v-if="result.first">, {{ result.first }} to {{ result.last }}</span></h2>
              <svg role="img" :aria-label="'Responses per month, ' + result.perMonth.length + ' months'" :viewBox="'0 0 ' + (result.perMonth.length * 36 + 12) + ' 130'" :width="Math.min(result.perMonth.length * 36 + 12, 900)" height="130" style="max-width:100%; display:block; margin-top:0.5rem;">
                <g v-for="c in columns(months(result.perMonth))" :key="c.value">
                  <rect :x="c.x" :y="c.y" :width="c.w" :height="c.h" rx="3" fill="var(--fa-1)"><title>{{ c.label }}: {{ c.count }}</title></rect>
                  <text :x="c.x + c.w / 2" :y="c.y - 3" text-anchor="middle" font-size="9" fill="var(--fa-ink)">{{ c.count }}</text>
                  <text :x="c.x + c.w / 2" y="122" text-anchor="middle" font-size="8" fill="var(--fa-muted)">{{ c.label.slice(2) }}</text>
                </g>
              </svg>
              <button type="button" class="fa-link" :aria-expanded="open.months ? 'true' : 'false'" @click="toggle('months')">{{ open.months ? 'Hide table' : 'Show as table' }}</button>
              <table v-if="open.months" class="fa-table">
                <caption class="visually-hidden">Responses per month</caption>
                <thead><tr><th scope="col">Month</th><th scope="col">Responses</th></tr></thead>
                <tbody><tr v-for="m in result.perMonth" :key="m.month"><th scope="row">{{ m.month }}</th><td class="num">{{ m.count }}</td></tr></tbody>
              </table>
            </div>

            <div v-for="q in result.questions" :key="q.id" class="fa-question">
              <h3 style="font-size:0.95rem; font-weight:600;">{{ q.label }}</h3>
              <p style="font-size:0.8rem; color:var(--fa-muted); margin:0.2rem 0 0.6rem;">
                Answered by {{ q.answered }} of {{ q.total }}<span v-if="q.multiple"> · more than one answer allowed, so percentages can add up to more than 100</span><span v-if="q.suppressed"> · counts under 5 are hidden, with others where needed, so no one can be singled out; the grey part shows the hidden answers together</span><span v-if="q.inferred"> · question type guessed from the answers</span>
              </p>

              <div v-if="q.chart === 'donut'" style="display:flex; flex-wrap:wrap; gap:1rem 2rem; align-items:center;">
                <p v-if="q.suppressed && q.answered > 0 && donut(q.options, q.answered).length === 0" style="font-size:0.8rem; color:var(--fa-muted); max-width:14rem;">No chart: every count is under 5, so the counts are hidden.</p>
                <svg v-else role="img" :aria-label="summary(q)" viewBox="0 0 120 120" width="140" height="140">
                  <circle v-if="q.answered === 0 || donut(q.options, q.answered).length === 0" cx="60" cy="60" r="45" fill="none" stroke="var(--fa-track)" stroke-width="22"/>
                  <template v-for="slice in donut(q.options, q.answered)">
                    <circle v-if="slice.full" :key="'c' + slice.i" cx="60" cy="60" r="45" fill="none" stroke-width="22" :stroke="slice.hidden ? 'var(--fa-hidden)' : 'var(--fa-' + (slice.i + 1) + ')'"><title>{{ slice.label }}</title></circle>
                    <path v-else :key="'p' + slice.i" :d="slice.d" :fill="slice.hidden ? 'var(--fa-hidden)' : 'var(--fa-' + (slice.i + 1) + ')'"><title>{{ slice.label }}</title></path>
                    <text v-if="slice.showLabel" :key="'t' + slice.i" :x="slice.lx" :y="slice.ly" text-anchor="middle" dominant-baseline="central" font-size="9" font-weight="600" fill="#111" aria-hidden="true">{{ slice.text }}</text>
                  </template>
                </svg>
                <ul style="list-style:none; padding:0; margin:0; font-size:0.85rem;">
                  <li v-for="(o, i) in q.options" :key="o.label" style="margin:0.25rem 0;"><span :class="'fa-swatch fa-s' + (i + 1)" aria-hidden="true"></span>{{ o.label }}: <strong>{{ withPercent(o) }}</strong></li>
                  <li v-if="hiddenTotal(q.options.map(function (o) { return o.count; }), q.answered) > 0" style="margin:0.25rem 0;"><span class="fa-swatch fa-hidden" aria-hidden="true"></span>Hidden (the counts under 5, together): <strong>{{ hiddenTotal(q.options.map(function (o) { return o.count; }), q.answered) }}</strong></li>
                </ul>
              </div>

              <div v-else-if="q.chart === 'bars'" role="img" :aria-label="summary(q)">
                <div v-for="o in q.options" :key="o.label" :title="o.label + ': ' + withPercent(o)" style="display:grid; grid-template-columns:minmax(6rem, 14rem) 1fr auto; gap:0.75rem; align-items:center; font-size:0.85rem; margin:0.3rem 0;">
                  <span>{{ o.label }}</span>
                  <span style="display:block; height:0.9rem;"><span v-if="o.count" class="fa-s1" :style="{ display: 'block', height: '100%', width: barWidth(o, q.options) + '%', borderRadius: '0 4px 4px 0' }"></span></span>
                  <span style="white-space:nowrap;">{{ withPercent(o) }}</span>
                </div>
              </div>

              <div v-else-if="q.chart === 'columns'">
                <svg role="img" :aria-label="summary(q)" :viewBox="'0 0 ' + (q.points.length * 36 + 12) + ' 130'" :width="q.points.length * 36 + 12" height="130" style="max-width:100%; display:block;">
                  <g v-for="c in columns(q.points)" :key="c.value">
                    <rect :x="c.x" :y="c.y" :width="c.w" :height="c.h" rx="3" fill="var(--fa-1)"><title>{{ c.value }}: {{ count(c.count) }}</title></rect>
                    <text :x="c.x + c.w / 2" :y="c.y - 3" text-anchor="middle" font-size="9" fill="var(--fa-ink)">{{ c.count === null ? '<5' : c.count }}</text>
                    <text :x="c.x + c.w / 2" y="122" text-anchor="middle" font-size="9" fill="var(--fa-muted)">{{ c.value }}</text>
                  </g>
                </svg>
                <p style="font-size:0.8rem; color:var(--fa-muted);"><span v-if="q.leftLabel">{{ q.points[0].value }} = {{ q.leftLabel }}</span><span v-if="q.rightLabel"> · {{ q.points[q.points.length - 1].value }} = {{ q.rightLabel }}</span><span v-if="q.mean !== null"> · mean {{ q.mean }} · median {{ q.median }}</span></p>
              </div>

              <div v-else-if="q.chart === 'stacked'">
                <ul style="list-style:none; padding:0; margin:0 0 0.5rem; display:flex; flex-wrap:wrap; gap:0.25rem 1rem; font-size:0.8rem;">
                  <li v-for="(c, i) in q.columns" :key="c"><span :class="'fa-swatch fa-s' + (i % 5 + 1)" aria-hidden="true"></span>{{ c }}</li>
                  <li v-if="q.suppressed"><span class="fa-swatch fa-hidden" aria-hidden="true"></span>Hidden (counts under 5)</li>
                </ul>
                <div role="img" :aria-label="summary(q)">
                  <div v-for="row in q.rows" :key="row.label" style="display:grid; grid-template-columns:minmax(6rem, 14rem) 1fr; gap:0.75rem; align-items:center; font-size:0.85rem; margin:0.3rem 0;">
                    <span>{{ row.label }} <span style="color:var(--fa-muted);">({{ row.answered }})</span></span>
                    <span style="display:flex; gap:2px; height:1rem;">
                      <template v-for="(n, i) in row.counts">
                        <span v-if="n" :key="i" :class="'fa-s' + (i % 5 + 1) + ' fa-on-mark'" :title="q.columns[i] + ': ' + n" :style="{ flex: n + ' 0 0', borderRadius: '3px' }"><span v-if="n / row.answered >= 0.1" aria-hidden="true">{{ n }}</span></span>
                      </template>
                      <span v-if="hiddenTotal(row.counts, row.answered) > 0" class="fa-hidden fa-on-mark" :title="'Hidden (counts under 5): ' + hiddenTotal(row.counts, row.answered)" :style="{ flex: hiddenTotal(row.counts, row.answered) + ' 0 0', borderRadius: '3px' }"></span>
                    </span>
                  </div>
                </div>
              </div>

              <div v-else>
                <button v-if="q.answered > 0" type="button" class="fa-link" :aria-expanded="open[q.id + '-answers'] ? 'true' : 'false'" @click="toggle(q.id + '-answers')">{{ open[q.id + '-answers'] ? 'Hide answers' : 'Show answers (' + q.answered + ')' }}</button>
                <ul v-if="open[q.id + '-answers']" style="font-size:0.85rem; padding-left:1.1rem; margin-top:0.4rem;">
                  <li v-for="(a, i) in q.answers" :key="i" style="margin:0.25rem 0;">{{ a.text }} <span style="color:var(--fa-muted);">({{ a.date }})</span></li>
                </ul>
              </div>

              <template v-if="q.chart !== 'list'">
                <button type="button" class="fa-link" :aria-expanded="open[q.id] ? 'true' : 'false'" @click="toggle(q.id)">{{ open[q.id] ? 'Hide table' : 'Show as table' }}</button>
                <table v-if="open[q.id] && q.options" class="fa-table">
                  <caption class="visually-hidden">{{ q.label }}</caption>
                  <thead><tr><th scope="col">Answer</th><th scope="col">Count</th><th scope="col">Percent</th></tr></thead>
                  <tbody><tr v-for="o in q.options" :key="o.label"><th scope="row">{{ o.label }}</th><td class="num">{{ count(o.count) }}</td><td class="num">{{ o.percent === null ? '' : o.percent + '%' }}</td></tr></tbody>
                </table>
                <table v-if="open[q.id] && q.points" class="fa-table">
                  <caption class="visually-hidden">{{ q.label }}</caption>
                  <thead><tr><th scope="col">Answer</th><th scope="col">Count</th><th scope="col">Percent</th></tr></thead>
                  <tbody><tr v-for="p in q.points" :key="p.value"><th scope="row">{{ p.value }}</th><td class="num">{{ count(p.count) }}</td><td class="num">{{ p.percent === null ? '' : p.percent + '%' }}</td></tr></tbody>
                </table>
                <table v-if="open[q.id] && q.rows" class="fa-table">
                  <caption class="visually-hidden">{{ q.label }}</caption>
                  <thead><tr><th scope="col">Row</th><th v-for="c in q.columns" :key="c" scope="col">{{ c }}</th></tr></thead>
                  <tbody><tr v-for="row in q.rows" :key="row.label"><th scope="row">{{ row.label }}</th><td v-for="(n, i) in row.counts" :key="i" class="num">{{ count(n) }}</td></tr></tbody>
                </table>
              </template>
            </div>
          </div>
          <k-empty v-else-if="result && !loading" icon="chart">No responses match.</k-empty>
        </section>
      `
    },

    formaboutlinks: {
      data: function () {
        return {
          headline: 'Create link',
          formId: '',
          allKinds: {},
          savedKinds: [],
          subject: '',
          subjectText: '',
          link: '',
          linkSaved: true,
          loading: false,
          status: ''
        }
      },
      computed: {
        // The form's "Feedback is about" ticks as they are now, saved or not
        // (the panel keeps unsaved changes in the view's "changes" version).
        kinds: function () {
          const changes = this.$panel.view.props && this.$panel.view.props.versions
            ? this.$panel.view.props.versions.changes : null;
          let ticked = changes ? (changes.aboutkinds !== undefined ? changes.aboutkinds : changes.aboutKinds) : undefined;
          if (ticked === undefined || ticked === null) {
            ticked = this.savedKinds;
          } else if (typeof ticked === 'string') {
            ticked = ticked.split(',');
          }
          const known = this.allKinds;
          return ticked.map(function (k) { return String(k).trim(); })
            .filter(function (k) { return Object.prototype.hasOwnProperty.call(known, k); });
        },
        kindLabels: function () {
          const known = this.allKinds;
          return this.kinds.map(function (k) { return known[k]; });
        },
        kindsKey: function () {
          return this.kinds.join(',');
        }
      },
      watch: {
        kindsKey: function () {
          this.subject = '';
          this.subjectText = '';
          this.link = '';
        }
      },
      created: async function () {
        await this.reload();
        this.$panel.events.on('model.update', this.reload);
        this.$panel.events.on('content.publish', this.reload);
      },
      destroyed: function () {
        this.$panel.events.off('model.update', this.reload);
        this.$panel.events.off('content.publish', this.reload);
      },
      methods: {
        uid: function (name) {
          return 'fal-' + this._uid + '-' + name;
        },
        // Re-reads the saved ticks, e.g. after a save, so a link's warning
        // goes. Making a link can save a tick, so it is only remade while the
        // link doesn't work yet.
        reload: async function () {
          try {
            const response = await this.load();
            this.headline = response.headline || this.headline;
            this.formId = response.formId || '';
            this.allKinds = response.allKinds || {};
            this.savedKinds = response.savedKinds || [];
          } catch (error) {
            console.error('Failed to load the about links section:', error);
          }
          if (this.subject && !this.linkSaved) {
            this.makeLink();
          }
        },
        // Kirby's page picker dialog, fed by the choices route: search as you
        // type, a page at a time, newest first.
        choose: function () {
          const section = this;
          this.$panel.dialog.open({
            component: 'k-models-dialog',
            props: {
              endpoint: 'forms/about/choices',
              fetchParams: { form: this.formId, kinds: this.kinds.join(',') },
              multiple: false,
              max: 1,
              value: this.subject ? [this.subject] : [],
              empty: { icon: 'search', text: 'No ' + this.kindLabels.join(' or ').toLowerCase() + ' found.' }
            },
            on: {
              submit: function (items) {
                section.$panel.dialog.close();
                const item = items && items[0] && items[0].text ? items[0] : null;
                section.subject = item ? item.id : '';
                section.subjectText = item ? item.text + (item.info ? ' (' + item.info + ')' : '') : '';
                section.makeLink();
              }
            }
          });
        },
        makeLink: async function () {
          this.link = '';
          if (!this.subject) return;
          try {
            // Saves the page's kind in "Feedback is about" if it isn't saved,
            // so the link works without the editor saving the form first.
            const result = await this.$api.post('forms/about/link', { form: this.formId, subject: this.subject });
            this.link = result.link || '';
            this.linkSaved = result.saved !== false;
            if (result.savedNow && result.kind) {
              this.savedKinds = this.savedKinds.concat([result.kind]);
            }
            this.status = !this.link ? 'No link could be made for that page.'
              : (!this.linkSaved ? 'Link ready, but save the form first: until then it opens the form without naming the page.'
                : (result.savedNow ? 'Link ready. "Feedback is about: ' + result.kindLabel + '" has been saved on this form, so the link works now.' : 'Link ready.'));
          } catch (error) {
            this.status = 'The link could not be made.';
            console.error('Failed to make the about link:', error);
          }
        },
        copy: async function () {
          try {
            await navigator.clipboard.writeText(this.link);
            this.status = 'Link copied.' + (this.linkSaved ? '' : ' Save the form before sending it.');
          } catch (error) {
            this.$refs.link.select();
            this.status = 'Copying isn\'t available here: the link is selected, so copy it with your keyboard.';
          }
        }
      },
      template: `
        <section class="k-section k-formaboutlinks-section">
          <header class="k-section-header"><h2 class="k-headline">{{ headline }}</h2></header>
          <p v-if="kinds.length === 0" style="font-size:0.8rem; color:var(--color-text-dimmed);">
            To make a link that says which event (or other page) the feedback is about, tick it under
            "Feedback is about" in this form's settings.
          </p>
          <div v-else style="display:flex; flex-direction:column; gap:0.6rem; font-size:0.8rem;">
            <div style="display:flex; flex-direction:column; gap:0.35rem;">
              <p v-if="subjectText" style="margin:0; font-size:0.875rem;"><strong>About:</strong> {{ subjectText }}</p>
              <span><k-button icon="search" variant="filled" size="sm" @click="choose">{{ subject ? 'Change' : 'Choose ' + kindLabels.join(' or ').toLowerCase() + '…' }}</k-button></span>
            </div>
            <div v-if="link" style="display:flex; flex-direction:column; gap:0.25rem;">
              <label :for="uid('link')">Link to send</label>
              <input :id="uid('link')" ref="link" type="text" readonly :value="link" @focus="$event.target.select()" :aria-describedby="linkSaved ? null : uid('unsaved')" style="font-size:0.8rem; padding:0.3rem;">
              <p v-if="!linkSaved" :id="uid('unsaved')" style="margin:0; font-weight:600;">Save the form first: until then this link opens the form without naming the page.</p>
              <span><k-button icon="copy" variant="filled" size="sm" @click="copy">Copy link</k-button></span>
            </div>
          </div>
          <div role="status" aria-live="polite" style="font-size:0.8rem; color:var(--color-text-dimmed); margin-top:0.5rem;">{{ status }}</div>
        </section>
      `
    },

    formsinuse: {
      data: function () {
        return {
          headline: 'Forms in use',
          rows: [],
          builtAt: '',
          showDrafts: false,
          loading: true,
          status: ''
        }
      },
      computed: {
        shown: function () {
          return this.showDrafts ? this.rows : this.rows.filter(function (row) { return row.status !== 'draft'; });
        },
        draftCount: function () {
          return this.rows.filter(function (row) { return row.status === 'draft'; }).length;
        }
      },
      created: async function () {
        try {
          const response = await this.load();
          this.headline = response.headline || this.headline;
        } catch (error) {
          console.error('Failed to load the forms in use section:', error);
        }
        this.fetchRows(false);
      },
      methods: {
        fetchRows: async function (refresh) {
          this.loading = true;
          this.status = refresh ? 'Refreshing the list of forms…' : 'Loading the list of forms…';
          try {
            const list = await this.$api.get('forms/in-use', refresh ? { refresh: '1' } : {});
            this.rows = list.rows || [];
            this.builtAt = list.builtAt || '';
            this.status = 'Showing ' + this.shown.length + ' forms.';
          } catch (error) {
            this.status = 'The list of forms could not be loaded.';
            console.error('Failed to load the forms in use:', error);
          }
          this.loading = false;
        }
      },
      watch: {
        showDrafts: function () {
          this.status = 'Showing ' + this.shown.length + ' forms.';
        }
      },
      template: `
        <section class="k-section k-formsinuse-section">
          <header class="k-section-header" style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
            <h2 class="k-headline">{{ headline }}</h2>
            <label style="display: inline-flex; align-items: center; gap: 0.4rem; font-size: 0.875rem;">
              <input type="checkbox" v-model="showDrafts">
              Show drafts ({{ draftCount }})
            </label>
            <k-button icon="refresh" variant="filled" size="sm" :disabled="loading" @click="fetchRows(true)">Refresh</k-button>
          </header>

          <div role="status" aria-live="polite" style="font-size: 0.8rem; color: var(--color-text-dimmed); margin: 0.25rem 0 0.75rem;">
            {{ status }}<span v-if="builtAt && !loading"> List made {{ builtAt }}; it is kept for ten minutes unless refreshed.</span>
          </div>

          <div v-if="shown.length > 0" style="overflow-x: auto;">
            <table style="width: 100%; border-collapse: collapse;">
              <caption style="text-align: left; font-size: 0.8rem; color: var(--color-text-dimmed); padding-bottom: 0.5rem;">
                Every form on the site, those with the latest responses first. The content folder is the form's folder under site/content.
              </caption>
              <thead>
                <tr style="border-bottom: 2px solid var(--color-border);">
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Form</th>
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Where</th>
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Kind</th>
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Form type</th>
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Status</th>
                  <th scope="col" style="text-align: right; padding: 0.5rem; font-size: 0.75rem;">Responses</th>
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Last response</th>
                  <th scope="col" style="text-align: left; padding: 0.5rem; font-size: 0.75rem;">Content folder</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in shown" :key="row.id" style="border-bottom: 1px solid var(--color-border);">
                  <th scope="row" style="text-align: left; padding: 0.5rem; font-size: 0.875rem; font-weight: 500;">
                    <a :href="row.panelUrl" style="color: var(--color-text); text-decoration: underline;">{{ row.title }}</a>
                  </th>
                  <td style="padding: 0.5rem; font-size: 0.8rem;">{{ row.where || '(top level)' }}</td>
                  <td style="padding: 0.5rem; font-size: 0.8rem;">{{ row.kind }}</td>
                  <td style="padding: 0.5rem; font-size: 0.8rem;">{{ row.formType || '—' }}</td>
                  <td style="padding: 0.5rem; font-size: 0.8rem;">{{ row.status }}</td>
                  <td style="text-align: right; padding: 0.5rem; font-size: 0.875rem;">{{ row.responses }}</td>
                  <td style="padding: 0.5rem; font-size: 0.8rem;">{{ row.lastResponse || 'none' }}</td>
                  <td style="padding: 0.5rem; font-size: 0.75rem;"><code>{{ row.folder }}</code></td>
                </tr>
              </tbody>
            </table>
          </div>

          <k-empty v-else-if="!loading" icon="file-text">No forms found.</k-empty>
        </section>
      `
    },

    formsubmissionsindex: {
      data: function () {
        return {
          headline: 'Form Submissions',
          formTypes: [],
          totalCount: 0,
          exportAllUrl: '',
          exportAllLongUrl: ''
        }
      },
      computed: {
        // The Analysis tab exists only on the Forms page (form-library), not
        // where other sites show this section on their dashboards.
        onFormsPage: function () {
          return /\/pages\/form-library\/?$/.test(window.location.pathname);
        }
      },
      methods: {
        // The Forms page's Analysis tab, opened on this form type.
        analysisUrl: function (formType) {
          return window.location.pathname + '?tab=analysis&type=' + encodeURIComponent(formType);
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline     = response.headline;
          this.formTypes    = response.formTypes    || [];
          this.totalCount   = response.totalCount   || 0;
          this.exportAllUrl = response.exportAllUrl || '';
          this.exportAllLongUrl = response.exportAllLongUrl || '';
        } catch (error) {
          console.error("Failed to load form submissions index section:", error);
        }
      },
      template: `
        <section class="k-section k-formsubmissionsindex-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <div v-if="formTypes.length > 0" style="padding: 0.75rem 0 0.5rem;">
            <table style="width: 100%; border-collapse: collapse; margin-bottom: 1rem;">
              <thead>
                <tr style="border-bottom: 2px solid var(--color-border);">
                  <th style="text-align: left; padding: 0.5rem 0.75rem; font-size: 0.75rem; color: var(--color-text-dimmed); font-weight: 600;">Form type</th>
                  <th style="text-align: right; padding: 0.5rem 0.75rem; font-size: 0.75rem; color: var(--color-text-dimmed); font-weight: 600;">Submissions</th>
                  <th style="text-align: right; padding: 0.5rem 0.75rem; font-size: 0.75rem; color: var(--color-text-dimmed); font-weight: 600;">Export</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in formTypes"
                  :key="row.formType"
                  style="border-bottom: 1px solid var(--color-border);"
                >
                  <td style="padding: 0.6rem 0.75rem; font-size: 0.875rem;">{{ row.formType }}</td>
                  <td style="text-align: right; padding: 0.6rem 0.75rem; font-size: 0.875rem; font-weight: 500;">{{ row.count }}</td>
                  <td style="text-align: right; padding: 0.6rem 0.75rem;">
                    <a
                      :href="row.exportUrl"
                      style="font-size: 0.8rem; color: var(--color-blue-500, #2563eb); text-decoration: none; white-space: nowrap;"
                    >&#8595; CSV</a>
                    <a
                      :href="row.longExportUrl"
                      :aria-label="'Long CSV (one row per answer) for ' + row.formType"
                      style="font-size: 0.8rem; color: var(--color-blue-500, #2563eb); text-decoration: none; white-space: nowrap; margin-left: 0.75rem;"
                    >&#8595; Long CSV</a>
                    <a
                      v-if="onFormsPage"
                      :href="analysisUrl(row.formType)"
                      :aria-label="'Analyse ' + row.formType"
                      style="display: inline-block; padding: 0.3rem 0; font-size: 0.8rem; color: var(--color-blue-500, #2563eb); text-decoration: none; white-space: nowrap; margin-left: 0.75rem;"
                    >Analyse</a>
                  </td>
                </tr>
              </tbody>
              <tfoot>
                <tr style="border-top: 2px solid var(--color-border);">
                  <td style="padding: 0.6rem 0.75rem; font-size: 0.875rem; font-weight: 600;">Total</td>
                  <td style="text-align: right; padding: 0.6rem 0.75rem; font-size: 0.875rem; font-weight: 600;">{{ totalCount }}</td>
                  <td style="text-align: right; padding: 0.6rem 0.75rem;">
                    <a
                      :href="exportAllUrl"
                      style="font-size: 0.8rem; color: var(--color-blue-500, #2563eb); text-decoration: none; white-space: nowrap;"
                    >&#8595; All CSV</a>
                    <a
                      :href="exportAllLongUrl"
                      aria-label="All long CSV (one row per answer, every form type)"
                      style="font-size: 0.8rem; color: var(--color-blue-500, #2563eb); text-decoration: none; white-space: nowrap; margin-left: 0.75rem;"
                    >&#8595; All long CSV</a>
                  </td>
                </tr>
              </tfoot>
            </table>
          </div>

          <k-empty
            v-else
            icon="file-text"
          >
            No form submissions recorded yet.
          </k-empty>
        </section>
      `
    },

    formproblems: {
      data: function () {
        return {
          headline: 'Form check',
          problems: [],
          locked: [],
          announcement: '',
          failed: false
        }
      },
      created: function () {
        this.refresh(false);
        this.$panel.events.on('model.update', this.refreshAfterSave);
      },
      destroyed: function () {
        this.$panel.events.off('model.update', this.refreshAfterSave);
      },
      methods: {
        lockedAnnouncement: function () {
          const locked = this.locked.length;
          return locked === 0 ? '' : ' ' + locked + ' question' + (locked === 1 ? ' is' : 's are') + ' locked by responses.';
        },
        refreshAfterSave: function () {
          this.refresh(true);
        },
        // Announces the outcome through the persistent live region only after
        // a save, not on first load.
        refresh: async function (announce) {
          try {
            const response = await this.load();
            this.failed = false;
            this.headline = response.headline;
            this.problems = response.problems || [];
            this.locked = response.locked || [];
            if (announce) {
              const count = this.problems.length;
              this.announcement = (count === 0
                ? 'Form check: no problems found.'
                : 'Form check: ' + count + ' problem' + (count === 1 ? '' : 's') + ' found.')
                + this.lockedAnnouncement();
            }
          } catch (error) {
            this.failed = true;
            console.error("Failed to load form problems section:", error);
          }
        }
      },
      template: `
        <section class="k-section k-formproblems-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>
          <div role="status" aria-live="polite" class="sr-only" style="position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0;">{{ announcement }}</div>
          <k-box v-if="failed" theme="negative" text="The form check could not be loaded. Reload the page to try again." />
          <k-box v-else-if="problems.length > 0" theme="notice">
            <div>
              <p style="margin-bottom: 0.5rem;">Things to check on this form:</p>
              <ul style="list-style: disc; padding-left: 1.25rem;">
                <li v-for="(problem, index) in problems" :key="index">{{ problem }}</li>
              </ul>
            </div>
          </k-box>
          <k-box v-else theme="positive" text="No problems found." />
          <div v-if="locked.length > 0" style="margin-top: 0.75rem; font-size: 0.875rem;">
            <h3 style="font-weight: var(--font-bold); margin-bottom: 0.25rem;">Locked by responses</h3>
            <p style="margin-bottom: 0.4rem;">This form has responses, so these questions can't be renamed or removed. Their labels, help text and options can still change.</p>
            <ul style="list-style: disc; padding-left: 1.25rem;">
              <li v-for="question in locked" :key="question.key">
                {{ question.label || 'No label' }}
                <span style="color: var(--color-text-dimmed);">(field name {{ question.key }})</span>
              </li>
            </ul>
          </div>
        </section>
      `
    },

    formsectioncheck: {
      data: function () {
        return {
          headline: 'What forms get',
          questions: [],
          problems: [],
          locked: [],
          announcement: '',
          failed: false
        }
      },
      created: function () {
        this.refresh(false);
        this.$panel.events.on('model.update', this.refreshAfterSave);
      },
      destroyed: function () {
        this.$panel.events.off('model.update', this.refreshAfterSave);
      },
      methods: {
        lockedAnnouncement: function () {
          const locked = this.locked.length;
          return locked === 0 ? '' : ' ' + locked + ' question' + (locked === 1 ? ' is' : 's are') + ' locked by responses.';
        },
        refreshAfterSave: function () {
          this.refresh(true);
        },
        // Announces the outcome through the persistent live region only after
        // a save, not on first load.
        refresh: async function (announce) {
          try {
            const response = await this.load();
            this.failed = false;
            this.headline = response.headline;
            this.questions = (response.check && response.check.questions) || [];
            this.problems = (response.check && response.check.problems) || [];
            this.locked = response.locked || [];
            if (announce) {
              const count = this.problems.length;
              this.announcement = (count === 0
                ? 'Section check: no problems found.'
                : 'Section check: ' + count + ' problem' + (count === 1 ? '' : 's') + ' found.')
                + this.lockedAnnouncement();
            }
          } catch (error) {
            this.failed = true;
            console.error("Failed to load form section check:", error);
          }
        }
      },
      template: `
        <section class="k-section k-formsectioncheck-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>
          <div role="status" aria-live="polite" class="sr-only" style="position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0;">{{ announcement }}</div>
          <k-box v-if="failed" theme="negative" text="The section check could not be loaded. Reload the page to try again." style="margin-bottom: 0.75rem;" />
          <k-box v-else-if="problems.length > 0" theme="notice" style="margin-bottom: 0.75rem;">
            <div>
              <p style="margin-bottom: 0.5rem;">Problems with this section (forms leave these parts out):</p>
              <ul style="list-style: disc; padding-left: 1.25rem;">
                <li v-for="(problem, index) in problems" :key="index">{{ problem }}</li>
              </ul>
            </div>
          </k-box>
          <k-box v-else theme="positive" text="No problems found." style="margin-bottom: 0.75rem;" />
          <p v-if="questions.length === 0" style="font-size: 0.875rem; color: var(--color-text-dimmed);">No questions yet.</p>
          <ol v-else style="list-style: decimal; padding-left: 1.25rem; font-size: 0.875rem;">
            <li v-for="(question, index) in questions" :key="index" style="margin-bottom: 0.4rem;">
              {{ question.label || 'Question ' + (index + 1) + ' (no label)' }}
              <span style="color: var(--color-text-dimmed);">({{ question.type }}<template v-if="question.from">, from {{ question.from }}</template>)</span>
            </li>
          </ol>
          <div v-if="locked.length > 0" style="margin-top: 0.75rem; font-size: 0.875rem;">
            <h3 style="font-weight: var(--font-bold); margin-bottom: 0.25rem;">Locked by responses</h3>
            <p style="margin-bottom: 0.4rem;">Forms using this section have responses to these questions, so they can't be renamed or removed. Their labels, help text and options can still change.</p>
            <ul style="list-style: disc; padding-left: 1.25rem;">
              <li v-for="question in locked" :key="question.key">
                {{ question.label || 'No label' }}
                <span style="color: var(--color-text-dimmed);">(field name {{ question.key }}; responses to {{ question.forms.join(', ') }})</span>
              </li>
            </ul>
          </div>
        </section>
      `
    },

    formsubmissionexport: {
      data: function () {
        return {
          headline: 'Export Submissions',
          submissionCount: 0,
          exportUrl: ''
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.submissionCount = response.submissionCount;
          this.exportUrl = response.exportUrl;
        } catch (error) {
          console.error("Failed to load form submission export section:", error);
        }
      },
      template: `
        <section class="k-section k-formsubmissionexport-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>
          <div style="padding: 0.75rem 0 0.5rem;">
            <p style="margin-bottom: 0.75rem; color: var(--color-text-dimmed); font-size: 0.875rem;">
              {{ submissionCount }} submission{{ submissionCount !== 1 ? 's' : '' }} available for export.
            </p>
            <a
              v-if="submissionCount > 0"
              :href="exportUrl"
              style="display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.5rem 1rem; background: var(--color-blue-500, #2563eb); color: #fff; border-radius: var(--rounded); font-size: 0.875rem; font-weight: 500; text-decoration: none;"
            >
              &#8595; Download CSV
            </a>
            <k-empty v-else icon="file-text">
              No submissions to export yet.
            </k-empty>
          </div>
        </section>
      `
    },

    glossarylinks: {
      data: function () {
        return {
          headline: 'Glossary Links',
          pageId: '',
          enabled: false,
          matches: [],
          selected: {},
          loading: false,
          loaded: false,
          applying: false,
          appliedCount: null,
          error: ''
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.pageId = response.pageId;
          this.enabled = response.enabled;
        } catch (error) {
          console.error("Failed to load glossary links section:", error);
        }
      },
      computed: {
        selectedCount: function () {
          return this.matches.filter((m, i) => this.selected[i]).length;
        }
      },
      methods: {
        preview: async function () {
          this.loading = true;
          this.error = '';
          this.appliedCount = null;
          try {
            const response = await this.$api.get('glossary/preview-links', { page: this.pageId });
            if (response.error) {
              throw new Error(response.error);
            }
            this.matches = response.matches || [];
            const selected = {};
            this.matches.forEach((m, i) => { selected[i] = true; });
            this.selected = selected;
            this.loaded = true;
          } catch (error) {
            this.error = error.message || 'Scanning for glossary links failed';
          } finally {
            this.loading = false;
          }
        },
        reload: async function () {
          await this.$reload();
          this.appliedCount = null;
        },
        apply: async function () {
          const selections = this.matches
            .filter((m, i) => this.selected[i])
            .map(m => ({ blockId: m.blockId, term: m.term }));
          if (selections.length === 0) {
            return;
          }
          this.applying = true;
          this.error = '';
          try {
            const response = await this.$api.post('glossary/apply-links', {
              page: this.pageId,
              selections: selections
            });
            if (response.error) {
              throw new Error(response.error);
            }
            this.appliedCount = response.applied;
            this.matches = [];
            this.loaded = false;
          } catch (error) {
            this.error = error.message || 'Applying glossary links failed';
          } finally {
            this.applying = false;
          }
        }
      },
      template: `
        <section v-if="enabled" class="k-section k-glossarylinks-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>
          <div style="padding: 0.75rem 0 0.5rem;">
            <div v-if="appliedCount !== null" style="margin-bottom: 0.75rem;">
              <p aria-live="polite" style="margin-bottom: 0.5rem; color: var(--color-green-700, #15803d); font-size: 0.875rem;">
                {{ appliedCount }} glossary link{{ appliedCount !== 1 ? 's' : '' }} added.
              </p>
              <k-button icon="refresh" variant="filled" @click="reload">
                Reload to see the updated content
              </k-button>
            </div>
            <p v-if="error" aria-live="assertive" style="margin-bottom: 0.75rem; color: var(--color-red-600, #dc2626); font-size: 0.875rem;">
              {{ error }}
            </p>
            <k-button
              v-if="!loaded"
              :disabled="loading"
              icon="book"
              variant="filled"
              @click="preview"
            >
              {{ loading ? 'Scanning content…' : 'Preview glossary links' }}
            </k-button>
            <template v-if="loaded">
              <k-empty v-if="matches.length === 0" icon="book">
                No new glossary links found in this page's content.
              </k-empty>
              <template v-else>
                <p style="margin-bottom: 0.5rem; color: var(--color-text-dimmed); font-size: 0.875rem;">
                  Untick any links you don't want, then apply. Unsaved changes to
                  this page should be saved first.
                </p>
                <ul style="list-style: none; padding: 0; margin: 0 0 0.75rem;">
                  <li v-for="(match, index) in matches" :key="index" style="padding: 0.35rem 0; border-bottom: 1px solid var(--color-border);">
                    <label style="display: flex; gap: 0.5rem; align-items: baseline; cursor: pointer;">
                      <input type="checkbox" v-model="selected[index]">
                      <span style="font-size: 0.875rem;">
                        <strong>{{ match.term }}</strong><br>
                        <span style="color: var(--color-text-dimmed);">
                          …{{ match.contextBefore }} <mark>{{ match.matchedText }}</mark> {{ match.contextAfter }}…
                        </span>
                      </span>
                    </label>
                  </li>
                </ul>
                <k-button
                  :disabled="applying || selectedCount === 0"
                  icon="check"
                  variant="filled"
                  @click="apply"
                >
                  {{ applying ? 'Applying…' : 'Add ' + selectedCount + ' link' + (selectedCount !== 1 ? 's' : '') }}
                </k-button>
              </template>
              <k-button
                :disabled="loading || applying"
                icon="refresh"
                @click="preview"
              >
                Rescan
              </k-button>
            </template>
          </div>
        </section>
      `
    },

    glossaryaddtopages: {
      // Three-phase site-wide tool: a read-only scan collects matches, the
      // editor reviews them (each pre-selected), and only confirmed links are
      // applied. Scanning never writes, so a full-site pass cannot trigger
      // update hooks or cache flushes; updates happen only in the short apply
      // phase, for the handful of confirmed pages.
      data: function () {
        return {
          headline: 'Add to Pages',
          pageId: '',
          term: '',
          enabled: false,
          log: [],
          phase: 'idle', // idle | scanning | reviewing | applying | done
          scanned: 0,
          scanTotal: 0,
          applyDone: 0,
          applyTotal: 0,
          matches: [],
          selected: {},
          skipped: [],
          addedLinks: 0,
          error: ''
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.pageId = response.pageId;
          this.term = response.term;
          this.enabled = response.enabled;
          this.log = response.log || [];
        } catch (error) {
          console.error("Failed to load glossary add-to-pages section:", error);
        }
      },
      computed: {
        selectedCount: function () {
          return this.matches.filter((m, i) => this.selected[i]).length;
        },
        busy: function () {
          return this.phase === 'scanning' || this.phase === 'applying';
        }
      },
      methods: {
        // POST with a client-side timeout and one retry; returns null when
        // both attempts fail so callers can skip the batch and continue —
        // one bad batch must never freeze the whole run
        postWithRetry: async function (path, body) {
          for (let attempt = 0; attempt < 2; attempt++) {
            try {
              const response = await Promise.race([
                this.$api.post(path, body),
                new Promise((resolve, reject) =>
                  setTimeout(() => reject(new Error('Request timed out')), 30000)
                )
              ]);
              if (response && response.error) {
                throw new Error(response.error);
              }
              return response;
            } catch (error) {
              // fall through to the next attempt; after the last one the
              // loop exits and null tells the caller to skip this batch
            }
          }
          return null;
        },
        scan: async function () {
          if (this.busy) {
            return;
          }
          this.error = '';
          this.matches = [];
          this.selected = {};
          this.skipped = [];
          this.scanned = 0;
          this.scanTotal = 0;
          this.addedLinks = 0;
          this.phase = 'scanning';
          try {
            const candidates = await this.$api.get('glossary/add-to-pages/candidates');
            if (candidates.error) {
              throw new Error(candidates.error);
            }
            let queue = candidates.pages || [];
            this.scanTotal = queue.length;
            const batchSize = 50;
            let consecutiveFailures = 0;
            while (queue.length > 0) {
              const batch = queue.slice(0, batchSize);
              const response = await this.postWithRetry('glossary/add-to-pages/scan', {
                item: this.pageId,
                pages: batch
              });
              if (response === null) {
                consecutiveFailures++;
                if (consecutiveFailures >= 3) {
                  throw new Error('Scanning stopped: three batches in a row failed. Skipped pages are listed below.');
                }
                this.skipped.push(...batch);
                queue = queue.slice(batch.length);
              } else {
                consecutiveFailures = 0;
                this.matches.push(...(response.matches || []));
                // the route is time-budgeted and may process only part of the
                // batch; resume from wherever it actually got to
                const processed = Math.max(1, response.processed || batch.length);
                queue = queue.slice(processed);
              }
              this.scanned = this.scanTotal - queue.length;
            }
            const selected = {};
            this.matches.forEach((m, i) => { selected[i] = true; });
            this.selected = selected;
            this.phase = 'reviewing';
          } catch (error) {
            this.error = error.message || 'Scanning for glossary links failed';
            this.phase = 'idle';
          }
        },
        setAllSelected: function (value) {
          const selected = {};
          this.matches.forEach((m, i) => { selected[i] = value; });
          this.selected = selected;
        },
        cancelReview: function () {
          this.matches = [];
          this.selected = {};
          this.phase = 'idle';
        },
        apply: async function () {
          if (this.busy) {
            return;
          }
          // group the confirmed matches into ordered per-page selections
          const groupsMap = new Map();
          this.matches.forEach((match, index) => {
            if (!this.selected[index]) {
              return;
            }
            if (!groupsMap.has(match.pageId)) {
              groupsMap.set(match.pageId, []);
            }
            groupsMap.get(match.pageId).push(match.blockId);
          });
          let groups = Array.from(groupsMap, ([page, blockIds]) => ({ page: page, blockIds: blockIds }));
          if (groups.length === 0) {
            return;
          }
          this.error = '';
          this.applyTotal = groups.length;
          this.applyDone = 0;
          this.phase = 'applying';
          try {
            const chunkSize = 20;
            let consecutiveFailures = 0;
            while (groups.length > 0) {
              const chunk = groups.slice(0, chunkSize);
              const response = await this.postWithRetry('glossary/add-to-pages/apply', {
                item: this.pageId,
                selections: chunk
              });
              if (response === null) {
                consecutiveFailures++;
                if (consecutiveFailures >= 3) {
                  throw new Error('Applying stopped: three batches in a row failed. Skipped pages are listed below.');
                }
                this.skipped.push(...chunk.map((group) => group.page));
                groups = groups.slice(chunk.length);
              } else {
                consecutiveFailures = 0;
                (response.results || []).forEach((result) => {
                  this.log.push(result);
                  this.addedLinks += result.applied;
                });
                const processed = Math.max(1, response.processed || chunk.length);
                groups = groups.slice(processed);
              }
              this.applyDone = this.applyTotal - groups.length;
            }
            this.matches = [];
            this.selected = {};
            this.phase = 'done';
          } catch (error) {
            // matches are kept so the editor can retry applying
            this.error = error.message || 'Adding glossary links failed';
            this.phase = 'reviewing';
          }
        },
        clearLog: async function () {
          try {
            const response = await this.$api.post('glossary/add-to-pages/clear-log', {
              item: this.pageId
            });
            if (response.error) {
              throw new Error(response.error);
            }
            this.log = [];
            this.addedLinks = 0;
          } catch (error) {
            this.error = error.message || 'Clearing the log failed';
          }
        }
      },
      template: `
        <section v-if="enabled" class="k-section k-glossaryaddtopages-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>
          <div style="padding: 0.75rem 0 0.5rem;">
            <p style="margin-bottom: 0.75rem; color: var(--color-text-dimmed); font-size: 0.875rem;">
              Scans every page on the site for unlinked occurrences of
              "{{ term }}". Nothing is changed during the scan — you review
              the matches found and choose which to link to this glossary
              item. Confirmed links are recorded in the change log below.
            </p>
            <p v-if="phase === 'idle'" style="margin-bottom: 0.75rem; color: var(--color-orange-700, #b45309); font-size: 0.875rem;">
              <strong>Caution:</strong> for terms that are everyday words with
              other meanings, expect a long match list — review it carefully,
              or add links page by page instead.
            </p>
            <p v-if="error" aria-live="assertive" style="margin-bottom: 0.75rem; color: var(--color-red-600, #dc2626); font-size: 0.875rem;">
              {{ error }}
            </p>

            <template v-if="phase === 'idle'">
              <k-button icon="book" variant="filled" @click="scan">
                Scan the site for "{{ term }}"
              </k-button>
            </template>

            <p v-if="phase !== 'idle'" aria-live="polite" style="margin-bottom: 0.75rem; font-size: 0.875rem;">
              <span v-if="phase === 'scanning'">
                Scanning… {{ scanned }} of {{ scanTotal }} pages checked,
                {{ matches.length }} match{{ matches.length !== 1 ? 'es' : '' }} found.
                Nothing is changed until you confirm.
              </span>
              <span v-else-if="phase === 'reviewing' && matches.length === 0">
                No unlinked occurrences of "{{ term }}" were found.
              </span>
              <span v-else-if="phase === 'reviewing'">
                {{ matches.length }} match{{ matches.length !== 1 ? 'es' : '' }} found.
                Untick any you don't want, then apply.
              </span>
              <span v-else-if="phase === 'applying'">
                Applying… {{ applyDone }} of {{ applyTotal }} page{{ applyTotal !== 1 ? 's' : '' }} updated.
              </span>
              <span v-else-if="phase === 'done'" style="color: var(--color-green-700, #15803d);">
                {{ addedLinks }} link{{ addedLinks !== 1 ? 's' : '' }} added.
              </span>
            </p>

            <template v-if="phase === 'reviewing'">
              <template v-if="matches.length > 0">
                <p style="margin-bottom: 0.5rem;">
                  <k-button size="xs" @click="setAllSelected(true)">Select all</k-button>
                  <k-button size="xs" @click="setAllSelected(false)">Select none</k-button>
                </p>
                <ul style="list-style: none; padding: 0; margin: 0 0 0.75rem; max-height: 24rem; overflow-y: auto;">
                  <li v-for="(match, index) in matches" :key="index" style="padding: 0.35rem 0; border-bottom: 1px solid var(--color-border);">
                    <label style="display: flex; gap: 0.5rem; align-items: baseline; cursor: pointer;">
                      <input type="checkbox" v-model="selected[index]">
                      <span style="font-size: 0.875rem;">
                        <a :href="match.panelUrl" target="_blank" rel="noopener" title="Opens in a new tab"><strong>{{ match.pageTitle }}</strong> ↗</a><br>
                        <span style="color: var(--color-text-dimmed);">
                          …{{ match.contextBefore }} <mark>{{ match.matchedText }}</mark> {{ match.contextAfter }}…
                        </span>
                      </span>
                    </label>
                  </li>
                </ul>
                <k-button
                  :disabled="selectedCount === 0"
                  icon="check"
                  variant="filled"
                  @click="apply"
                >
                  Add {{ selectedCount }} link{{ selectedCount !== 1 ? 's' : '' }}
                </k-button>
                <k-button icon="cancel" @click="cancelReview">
                  Cancel
                </k-button>
              </template>
              <k-button v-if="matches.length === 0" icon="cancel" @click="cancelReview">
                Back
              </k-button>
            </template>

            <template v-if="phase === 'done'">
              <k-button icon="check" @click="phase = 'idle'">
                OK
              </k-button>
            </template>

            <p v-if="skipped.length > 0" style="margin: 0.75rem 0; color: var(--color-orange-700, #b45309); font-size: 0.875rem;">
              {{ skipped.length }} page{{ skipped.length !== 1 ? 's were' : ' was' }} skipped because of
              failed requests: {{ skipped.slice(0, 10).join(', ') }}<template v-if="skipped.length > 10"> …</template>
            </p>

            <template v-if="log.length > 0 && (phase === 'idle' || phase === 'done')">
              <h3 style="margin: 1rem 0 0.5rem; font-size: 0.875rem; font-weight: 600;">Change log</h3>
              <ul style="list-style: none; padding: 0; margin: 0 0 0.75rem;">
                <li v-for="(entry, index) in log" :key="index" style="padding: 0.35rem 0; border-bottom: 1px solid var(--color-border); font-size: 0.875rem;">
                  <a :href="entry.panelUrl"><strong>{{ entry.title }}</strong></a>
                  — {{ entry.applied }} link{{ entry.applied !== 1 ? 's' : '' }}
                  <span style="color: var(--color-text-dimmed);">({{ entry.date }})</span>
                  <ul v-if="entry.contexts && entry.contexts.length" style="list-style: none; padding: 0 0 0 1rem; margin: 0.25rem 0 0;">
                    <li v-for="(context, contextIndex) in entry.contexts" :key="contextIndex" style="color: var(--color-text-dimmed);">
                      …{{ context }}…
                    </li>
                  </ul>
                </li>
              </ul>
              <k-button icon="trash" @click="clearLog">
                Clear log
              </k-button>
            </template>
          </div>
        </section>
      `
    },

    searchindexstats: {
      data: function () {
        return {
          headline: null,
          stats: { total_pages: 0, last_rebuild: null },
          rebuilding: false
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.stats = response.stats || this.stats;
        } catch (error) {
          console.error("Failed to load search index stats section:", error);
        }
      },
      methods: {
        rebuild: async function() {
          this.rebuilding = true;
          try {
            await this.$api.post('indexes/rebuild/search');
            const response = await this.load();
            this.stats = response.stats || this.stats;
          } catch (error) {
            this.$panel.notification.error("The search index could not be rebuilt: " + error.message);
          } finally {
            this.rebuilding = false;
          }
        }
      },
      template: `
        <section class="k-section k-searchindexstats-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <div style="padding: 0.75rem 0 0.5rem;">
            <div style="display: flex; align-items: center; gap: 1.5rem; padding: 0.75rem 1rem; background: var(--color-background); border-radius: var(--rounded);">
              <div>
                <strong>Search</strong>
              </div>
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                {{ stats.total_pages }} pages indexed
              </div>
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                Last rebuilt: {{ stats.last_rebuild || 'Never' }}
              </div>
              <div style="margin-left: auto;">
                <button
                  @click="rebuild"
                  :disabled="rebuilding"
                  style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.4rem 0.75rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.8rem;"
                >
                  <span v-if="rebuilding" style="display: inline-block; width: 0.8rem; height: 0.8rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: spin 0.6s linear infinite;"></span>
                  {{ rebuilding ? 'Rebuilding...' : 'Rebuild' }}
                </button>
              </div>
            </div>
          </div>

          <style>@keyframes spin { to { transform: rotate(360deg); } }</style>
        </section>
      `
    },

    contentindexstats: {
      data: function () {
        return {
          headline: null,
          indexes: [],
          rebuildingIndex: null
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.indexes = response.indexes || [];
        } catch (error) {
          console.error("Failed to load content index stats section:", error);
        }
      },
      methods: {
        rebuild: async function(indexName) {
          this.rebuildingIndex = indexName;
          try {
            await this.$api.post('indexes/rebuild/content', { name: indexName });
            const response = await this.load();
            this.indexes = response.indexes || [];
          } catch (error) {
            this.$panel.notification.error("The " + indexName + " index could not be rebuilt: " + error.message);
          } finally {
            this.rebuildingIndex = null;
          }
        }
      },
      template: `
        <section class="k-section k-contentindexstats-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <div v-if="indexes.length > 0" style="padding: 0.75rem 0 0.5rem;">
            <div v-for="idx in indexes" :key="idx.name" style="display: flex; align-items: center; gap: 1.5rem; margin-bottom: 0.75rem; padding: 0.75rem 1rem; background: var(--color-background); border-radius: var(--rounded);">
              <div>
                <strong style="text-transform: capitalize;">{{ idx.name }}</strong>
              </div>
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                {{ idx.total_rows }} pages indexed
              </div>
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                Last rebuilt: {{ idx.last_rebuild || 'Never' }}
              </div>
              <div style="margin-left: auto;">
                <button
                  @click="rebuild(idx.name)"
                  :disabled="rebuildingIndex === idx.name"
                  style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.4rem 0.75rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.8rem;"
                >
                  <span v-if="rebuildingIndex === idx.name" style="display: inline-block; width: 0.8rem; height: 0.8rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: spin 0.6s linear infinite;"></span>
                  {{ rebuildingIndex === idx.name ? 'Rebuilding...' : 'Rebuild' }}
                </button>
              </div>
            </div>
          </div>

          <k-empty
            v-else
            icon="database"
          >
            No content indexes registered.
          </k-empty>

        </section>
      `
    },

    searchanalytics: {
      data: function () {
        return {
          headline: null,
          topTerms: [],
          topKeywords: [],
          summary: { totalSearches: 0, uniqueTerms: 0, dateRange: { from: null, to: null } },
          canClearSearchLog: false,
          clearingSearchLog: false
        }
      },
      created: async function() {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.topTerms = response.topTerms || [];
          this.topKeywords = response.topKeywords || [];
          this.summary = response.summary || this.summary;
          this.canClearSearchLog = response.canClearSearchLog || false;
        } catch (error) {
          console.error("Failed to load search analytics section:", error);
        }
      },
      computed: {
        formattedDateRange: function() {
          if (!this.summary.dateRange.from || !this.summary.dateRange.to) {
            return 'No data';
          }
          const from = this.summary.dateRange.from.split(' ')[0];
          const to = this.summary.dateRange.to.split(' ')[0];
          return from === to ? from : `${from} to ${to}`;
        }
      },
      methods: {
        clearSearchLog: async function () {
          if (!window.confirm('Delete all logged search queries? This cannot be undone.')) {
            return;
          }
          this.clearingSearchLog = true;
          try {
            const response = await this.$api.post('search-log/clear', {});
            if (response.error) {
              throw new Error(response.error);
            }
            const deleted = response.deleted || 0;
            const response2 = await this.load();
            this.topTerms = response2.topTerms || [];
            this.topKeywords = response2.topKeywords || [];
            this.summary = response2.summary || this.summary;
            // Re-read alongside the rest of the section data, same as created()'s
            // initial load, rather than assuming a role can't change mid-session.
            this.canClearSearchLog = response2.canClearSearchLog || false;
            if (this.$panel && this.$panel.notification) {
              this.$panel.notification.success(
                deleted + ' logged search ' + (deleted === 1 ? 'query' : 'queries') + ' deleted.'
              );
            }
          } catch (error) {
            // Kirby's $api client (see Rc/Hc in the compiled panel bundle) throws an
            // Error whose .message is already set from the parsed JSON body
            // (response.json.message ?? response.json.error) for any non-2xx response
            // — e.g. the 403 PermissionException this route throws for a non-admin.
            // error.response.json is read directly too, in case that construction
            // ever fails to populate .message (e.g. a non-JSON error response).
            const fromBody = error.response && error.response.json
              && (error.response.json.message || error.response.json.error);
            const message = fromBody || error.message || 'Clearing the search log failed';
            if (this.$panel && this.$panel.notification) {
              this.$panel.notification.error(message);
            } else {
              console.error(message);
            }
          } finally {
            this.clearingSearchLog = false;
          }
        }
      },
      template: `
        <section class="k-section k-searchanalytics-section">
          <header class="k-section-header" style="display:flex;align-items:center;justify-content:space-between;">
            <h2 class="k-headline">{{ headline }}</h2>
            <k-button
              v-if="canClearSearchLog"
              icon="trash"
              :disabled="clearingSearchLog"
              @click="clearSearchLog"
            >
              {{ clearingSearchLog ? 'Clearing…' : 'Clear search log' }}
            </k-button>
          </header>

          <div v-if="topTerms.length > 0 || topKeywords.length > 0" class="k-searchanalytics-content">
            <!-- Summary Stats -->
            <div class="k-searchanalytics-summary" style="display: flex; gap: 2rem; margin-bottom: 1.5rem; padding: 1rem; background: var(--color-background); border-radius: var(--rounded);">
              <div>
                <strong style="font-size: 1.5rem;">{{ summary.totalSearches }}</strong>
                <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">Total Searches</div>
              </div>
              <div>
                <strong style="font-size: 1.5rem;">{{ summary.uniqueTerms }}</strong>
                <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">Unique Terms</div>
              </div>
              <div>
                <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">Date Range</div>
                <div>{{ formattedDateRange }}</div>
              </div>
            </div>

            <!-- Tables Container -->
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 2rem;">
              <!-- Top Search Terms -->
              <div>
                <h3 style="font-size: 0.875rem; font-weight: 600; margin-bottom: 0.75rem; color: var(--color-text-dimmed);">Top Search Terms</h3>
                <table style="width: 100%; border-collapse: collapse;">
                  <thead>
                    <tr style="border-bottom: 1px solid var(--color-border);">
                      <th style="text-align: left; padding: 0.5rem 0; font-weight: 600; font-size: 0.75rem; color: var(--color-text-dimmed);">Term</th>
                      <th style="text-align: right; padding: 0.5rem 0; font-weight: 600; font-size: 0.75rem; color: var(--color-text-dimmed);">Count</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(item, index) in topTerms" :key="'term-' + index" style="border-bottom: 1px solid var(--color-border);">
                      <td style="padding: 0.5rem 0; font-size: 0.875rem;">{{ item.term }}</td>
                      <td style="text-align: right; padding: 0.5rem 0; font-size: 0.875rem; font-weight: 500;">{{ item.count }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <!-- Top Keywords -->
              <div>
                <h3 style="font-size: 0.875rem; font-weight: 600; margin-bottom: 0.75rem; color: var(--color-text-dimmed);">Top Keywords</h3>
                <table style="width: 100%; border-collapse: collapse;">
                  <thead>
                    <tr style="border-bottom: 1px solid var(--color-border);">
                      <th style="text-align: left; padding: 0.5rem 0; font-weight: 600; font-size: 0.75rem; color: var(--color-text-dimmed);">Keyword</th>
                      <th style="text-align: right; padding: 0.5rem 0; font-weight: 600; font-size: 0.75rem; color: var(--color-text-dimmed);">Count</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(item, index) in topKeywords" :key="'keyword-' + index" style="border-bottom: 1px solid var(--color-border);">
                      <td style="padding: 0.5rem 0; font-size: 0.875rem;">{{ item.keyword }}</td>
                      <td style="text-align: right; padding: 0.5rem 0; font-size: 0.875rem; font-weight: 500;">{{ item.count }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <k-empty
            v-else
            icon="search"
          >
            No search data available yet.
          </k-empty>

        </section>
      `
    },

    filteredpages: {
      data: function () {
        return {
          // Config loaded from PHP section
          headline:      '',
          modelId:       '',
          filterDefs:    {},
          columnDefs:    [],
          pageSize:      25,
          searchEnabled: false,
          defaultSort:   'title asc',
          sortOptions:   [],
          template:      '',

          // Toolbar state (persisted in localStorage)
          active:      {},
          search:      '',
          currentSort: 'title asc',
          currentPage: 1,

          // Dropdown options fetched from API
          options: {},

          // Results
          items:      [],
          total:      0,
          totalPages: 0,
          loading:    false,

          _searchTimer: null
        };
      },

      created: async function () {
        try {
          var response = await this.load();
          this.headline      = response.headline      || '';
          this.modelId       = response.modelId       || '';
          this.filterDefs    = response.filters       || {};
          this.columnDefs    = response.columns       || [];
          this.pageSize      = response.pageSize      || 25;
          this.searchEnabled = response.search        || false;
          this.defaultSort   = response.sortBy        || 'title asc';
          this.sortOptions   = response.sortOptions   || [];
          this.template      = response.template      || '';
          this.currentSort   = response.sortBy        || 'title asc';

          // Initialise every filter field to '' so each select shows "Label: All"
          var initialActive = {};
          Object.keys(this.filterDefs).forEach(function (field) { initialActive[field] = ''; });
          this.active = initialActive;

          // Then overlay any persisted selections
          var saved = this.loadSavedState();
          if (saved.active)  Object.assign(this.active, saved.active);
          if (saved.search)  this.search      = saved.search;
          if (saved.sort)    this.currentSort = saved.sort;
          if (saved.page)    this.currentPage = saved.page;

          await Promise.all([this.loadOptions(), this.loadResults()]);
        } catch (error) {
          console.error('Failed to initialise filteredpages section:', error);
        }
      },

      computed: {
        filterFields: function () {
          return Object.keys(this.filterDefs);
        },
        sortField: function () {
          return this.currentSort.split(' ')[0] || 'title';
        },
        sortDir: function () {
          return (this.currentSort.split(' ')[1] || 'asc');
        },
        hasActiveFilters: function () {
          var self = this;
          return Object.keys(self.active).some(function (k) { return self.active[k] !== ''; });
        }
      },

      methods: {
        loadSavedState: function () {
          try {
            return JSON.parse(localStorage.getItem('bsbi-filteredpages-' + this.modelId) || '{}');
          } catch (e) {
            return {};
          }
        },

        saveState: function () {
          try {
            localStorage.setItem('bsbi-filteredpages-' + this.modelId, JSON.stringify({
              active:  this.active,
              search:  this.search,
              sort:    this.currentSort,
              page:    this.currentPage
            }));
          } catch (e) { /* storage unavailable */ }
        },

        loadOptions: async function () {
          try {
            this.options = await this.$api.get('filtered-pages/options?' + kbBuildQuery({
              model_id: this.modelId,
              template: this.template,
              filters:  JSON.stringify(this.filterDefs)
            }));
          } catch (e) {
            console.error('Failed to load filter options:', e);
          }
        },

        loadResults: async function () {
          if (!this.modelId) return;
          this.loading = true;
          try {
            var result = await this.$api.get('filtered-pages/results?' + kbBuildQuery({
              model_id:  this.modelId,
              template:  this.template,
              filters:   JSON.stringify(this.filterDefs),
              columns:   JSON.stringify(this.columnDefs),
              active:    JSON.stringify(this.active),
              search:    this.search,
              sort:      this.currentSort,
              page:      this.currentPage,
              page_size: this.pageSize
            }));
            this.items      = result.items      || [];
            this.total      = result.total      || 0;
            this.totalPages = result.totalPages || 0;
            this.saveState();
          } catch (e) {
            console.error('Failed to load filtered pages results:', e);
          } finally {
            this.loading = false;
          }
        },

        onFilterChange: function () {
          this.currentPage = 1;
          this.loadResults();
        },

        onSearchInput: function () {
          var self = this;
          clearTimeout(self._searchTimer);
          self._searchTimer = setTimeout(function () {
            self.currentPage = 1;
            self.loadResults();
          }, 300);
        },

        goToPage: function (page) {
          if (page < 1 || page > this.totalPages) return;
          this.currentPage = page;
          this.loadResults();
        },

        changeSort: function (field) {
          var parts = this.currentSort.split(' ');
          if (parts[0] === field) {
            this.currentSort = field + ' ' + (parts[1] === 'asc' ? 'desc' : 'asc');
          } else {
            this.currentSort = field + ' asc';
          }
          this.currentPage = 1;
          this.loadResults();
        },

        sortIcon: function (field) {
          var parts = this.currentSort.split(' ');
          if (parts[0] !== field) return '\u2195';
          return parts[1] === 'asc' ? '\u2191' : '\u2193';
        },

        isSortable: function (field) {
          return this.sortOptions.some(function (opt) { return opt.field === field; });
        },

        colWidth: function (width) {
          if (!width) return 'auto';
          var parts = String(width).split('/');
          if (parts.length === 2) {
            return (parseInt(parts[0]) / parseInt(parts[1]) * 100).toFixed(2) + '%';
          }
          return width;
        },

        colFlex: function (width) {
          if (!width) return '1 1 0';
          var parts = String(width).split('/');
          if (parts.length === 2) {
            return '0 0 ' + (parseInt(parts[0]) / parseInt(parts[1]) * 100).toFixed(2) + '%';
          }
          return '0 0 ' + width;
        },

        resetFilters: function () {
          this.active      = {};
          this.search      = '';
          this.currentPage = 1;
          this.loadResults();
        },

        navigateTo: function (url) {
          window.location.href = url;
        },

        displayValue: function (item, col) {
          if (col.field === 'title')  return item.title;
          if (col.field === 'status') return item.status;
          return (item.displayValues && item.displayValues[col.field]) || '';
        },

        isExcludeFilter: function (field) {
          return (this.filterDefs[field] && this.filterDefs[field].mode === 'exclude');
        },

        filterDefaultLabel: function (field) {
          var label = this.filterDefs[field] ? this.filterDefs[field].label : field;
          return this.isExcludeFilter(field) ? 'Exclude ' + label + ': None' : label + ': All';
        }
      },

      template: `
        <section class="k-section k-filteredpages-section">

          <style>
            .k-filteredpages-section .k-fp-item:hover { background: var(--color-gray-200) !important; }
          </style>

          <!-- Header -->
          <header class="k-section-header" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:0.75rem;">
            <h2 class="k-headline">{{ headline }}</h2>
            <k-button
              v-if="modelId"
              :dialog="'pages/create?parent=pages/' + modelId.split('/').join('+') + (template ? '&template=' + template : '')"
              icon="add"
              text="Add"
              size="sm"
              variant="filled"
            />
          </header>

          <!-- Filter bar: distinct lighter background -->
          <div style="background:var(--color-gray-100);border-radius:var(--rounded);padding:0.65rem 0.75rem;margin-bottom:0.75rem;">
            <div style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:center;">
              <input
                v-if="searchEnabled"
                type="text"
                v-model="search"
                @input="onSearchInput"
                placeholder="Search..."
                style="flex:1;min-width:160px;padding:0.4rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.875rem;background:var(--color-white);color:var(--color-text);"
              />
              <select
                v-for="field in filterFields"
                :key="field"
                v-model="active[field]"
                @change="onFilterChange"
                :style="'padding:0.4rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.875rem;background:var(--color-white);color:var(--color-text);cursor:pointer;' + (isExcludeFilter(field) && active[field] ? 'border-color:var(--color-negative,#c82829);' : '')"
              >
                <option value="">{{ filterDefaultLabel(field) }}</option>
                <option v-for="opt in (options[field] || [])" :key="opt.value" :value="opt.value">{{ opt.text }}</option>
              </select>
              <button
                v-if="hasActiveFilters || search"
                @click="resetFilters"
                style="padding:0.35rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.8rem;background:var(--color-white);color:var(--color-text-dimmed);cursor:pointer;"
              >Clear</button>
            </div>
          </div>

          <!-- Loading -->
          <div v-if="loading" style="padding:1rem 0;color:var(--color-text-dimmed);font-size:0.875rem;">Loading&hellip;</div>

          <!-- Results list -->
          <template v-else-if="items.length > 0">

            <!-- Column header row -->
            <div v-if="columnDefs.length > 1 || sortOptions.length > 0" style="display:flex;align-items:center;padding:0.25rem 0.75rem;margin-bottom:0.15rem;">
              <div
                v-for="col in columnDefs"
                :key="col.field"
                :style="'flex:' + colFlex(col.width) + ';min-width:0;font-size:0.7rem;font-weight:600;color:var(--color-text-dimmed);text-transform:uppercase;letter-spacing:0.05em;padding:0 0;' + (isSortable(col.field) ? 'cursor:pointer;user-select:none;' : '')"
                @click="isSortable(col.field) && changeSort(col.field)"
              >
                {{ col.label }}<span v-if="isSortable(col.field)" style="opacity:0.5;margin-left:0.2rem;">{{ sortIcon(col.field) }}</span>
              </div>
            </div>

            <!-- Item cards -->
            <div style="display:flex;flex-direction:column;gap:0.25rem;">
              <div
                v-for="item in items"
                :key="item.id"
                class="k-fp-item"
                style="display:flex;align-items:center;background:var(--color-white);border-radius:var(--rounded);overflow:hidden;cursor:pointer;"
                @click="navigateTo(item.panelUrl)"
              >
                <div
                  v-for="(col, idx) in columnDefs"
                  :key="col.field"
                  :style="'flex:' + colFlex(col.width) + ';min-width:0;display:flex;align-items:center;padding:0.75rem;font-size:0.875rem;overflow:hidden;'"
                >
                  <a v-if="idx === 0" :href="item.panelUrl" @click.stop
                     style="color:var(--color-text);text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ displayValue(item, col) }}</a>
                  <span v-else style="color:var(--color-text-dimmed);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ displayValue(item, col) }}</span>
                </div>
              </div>
            </div>

            <!-- Pagination -->
            <div v-if="totalPages > 1" style="display:flex;align-items:center;gap:1rem;padding:0.75rem 0;font-size:0.875rem;">
              <button @click="goToPage(currentPage - 1)" :disabled="currentPage <= 1"
                      :style="'padding:0.35rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.8rem;background:transparent;cursor:pointer;opacity:' + (currentPage <= 1 ? '0.4' : '1') + ';'"
              >&larr; Prev</button>
              <span style="color:var(--color-text-dimmed);">Page {{ currentPage }} of {{ totalPages }} &middot; {{ total }} total</span>
              <button @click="goToPage(currentPage + 1)" :disabled="currentPage >= totalPages"
                      :style="'padding:0.35rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.8rem;background:transparent;cursor:pointer;opacity:' + (currentPage >= totalPages ? '0.4' : '1') + ';'"
              >Next &rarr;</button>
            </div>
          </template>

          <!-- Empty state -->
          <k-empty v-else icon="page">
            No pages found{{ hasActiveFilters || search ? ' matching the current filters' : '' }}.
          </k-empty>

        </section>
      `
    },

    filteredfiles: {
      data: function () {
        return {
          headline:      '',
          modelId:       '',
          apiEndpoint:   'filtered-files',
          filterDefs:    {},
          columnDefs:    [],
          pageSize:      25,
          searchEnabled: false,
          defaultSort:   'filename asc',
          sortOptions:   [],
          uploadTemplate: 'image',

          active:      {},
          search:      '',
          currentSort: 'filename asc',
          currentPage: 1,

          options: {},

          items:      [],
          total:      0,
          totalPages: 0,
          loading:    false,

          _searchTimer: null
        };
      },

      created: async function () {
        try {
          var response = await this.load();
          this.headline      = response.headline             || '';
          this.modelId       = response.modelId             || '';
          this.apiEndpoint    = response.resolvedApiEndpoint  || 'filtered-files';
          this.uploadTemplate = response.uploadTemplate      || 'image';
          this.filterDefs    = response.filters             || {};
          this.columnDefs    = response.columns             || [];
          this.pageSize      = response.pageSize            || 25;
          this.searchEnabled = response.search              || false;
          this.defaultSort   = response.sortBy              || 'filename asc';
          this.sortOptions   = response.sortOptions         || [];
          this.currentSort   = response.sortBy              || 'filename asc';

          var initialActive = {};
          Object.keys(this.filterDefs).forEach(function (field) { initialActive[field] = ''; });
          this.active = initialActive;

          var saved = this.loadSavedState();
          if (saved.active)  Object.assign(this.active, saved.active);
          if (saved.search)  this.search      = saved.search;
          if (saved.sort)    this.currentSort = saved.sort;
          if (saved.page)    this.currentPage = saved.page;

          await Promise.all([this.loadOptions(), this.loadResults()]);
        } catch (error) {
          console.error('Failed to initialise filteredfiles section:', error);
        }
      },

      computed: {
        filterFields: function () {
          return Object.keys(this.filterDefs);
        },
        sortField: function () {
          return this.currentSort.split(' ')[0] || 'filename';
        },
        sortDir: function () {
          return (this.currentSort.split(' ')[1] || 'asc');
        },
        hasActiveFilters: function () {
          var self = this;
          return Object.keys(self.active).some(function (k) { return self.active[k] !== ''; });
        }
      },

      methods: {
        loadSavedState: function () {
          try {
            return JSON.parse(localStorage.getItem('bsbi-filteredfiles-' + this.modelId) || '{}');
          } catch (e) {
            return {};
          }
        },

        saveState: function () {
          try {
            localStorage.setItem('bsbi-filteredfiles-' + this.modelId, JSON.stringify({
              active:  this.active,
              search:  this.search,
              sort:    this.currentSort,
              page:    this.currentPage
            }));
          } catch (e) { /* storage unavailable */ }
        },

        loadOptions: async function () {
          try {
            this.options = await this.$api.get(this.apiEndpoint + '/options?' + kbBuildQuery({
              model_id: this.modelId,
              filters:  JSON.stringify(this.filterDefs)
            }));
          } catch (e) {
            console.error('Failed to load filter options:', e);
          }
        },

        loadResults: async function () {
          if (!this.modelId) return;
          this.loading = true;
          try {
            var result = await this.$api.get(this.apiEndpoint + '/results?' + kbBuildQuery({
              model_id:  this.modelId,
              filters:   JSON.stringify(this.filterDefs),
              columns:   JSON.stringify(this.columnDefs),
              active:    JSON.stringify(this.active),
              search:    this.search,
              sort:      this.currentSort,
              page:      this.currentPage,
              page_size: this.pageSize
            }));
            this.items      = result.items      || [];
            this.total      = result.total      || 0;
            this.totalPages = result.totalPages || 0;
            this.saveState();
          } catch (e) {
            console.error('Failed to load filtered files results:', e);
          } finally {
            this.loading = false;
          }
        },

        onFilterChange: function () {
          this.currentPage = 1;
          this.loadResults();
        },

        onSearchInput: function () {
          var self = this;
          clearTimeout(self._searchTimer);
          self._searchTimer = setTimeout(function () {
            self.currentPage = 1;
            self.loadResults();
          }, 300);
        },

        goToPage: function (page) {
          if (page < 1 || page > this.totalPages) return;
          this.currentPage = page;
          this.loadResults();
        },

        changeSort: function (field) {
          var parts = this.currentSort.split(' ');
          if (parts[0] === field) {
            this.currentSort = field + ' ' + (parts[1] === 'asc' ? 'desc' : 'asc');
          } else {
            this.currentSort = field + ' asc';
          }
          this.currentPage = 1;
          this.loadResults();
        },

        sortIcon: function (field) {
          var parts = this.currentSort.split(' ');
          if (parts[0] !== field) return '\u2195';
          return parts[1] === 'asc' ? '\u2191' : '\u2193';
        },

        isSortable: function (field) {
          return this.sortOptions.some(function (opt) { return opt.field === field; });
        },

        colWidth: function (width) {
          if (!width) return 'auto';
          var parts = String(width).split('/');
          if (parts.length === 2) {
            return (parseInt(parts[0]) / parseInt(parts[1]) * 100).toFixed(2) + '%';
          }
          return width;
        },

        colFlex: function (width) {
          if (!width) return '1 1 0';
          var parts = String(width).split('/');
          if (parts.length === 2) {
            return '0 0 ' + (parseInt(parts[0]) / parseInt(parts[1]) * 100).toFixed(2) + '%';
          }
          return '0 0 ' + width;
        },

        resetFilters: function () {
          var initialActive = {};
          Object.keys(this.filterDefs).forEach(function (field) { initialActive[field] = ''; });
          this.active      = initialActive;
          this.search      = '';
          this.currentPage = 1;
          this.loadResults();
        },

        navigateTo: function (url) {
          window.location.href = url;
        },

        displayValue: function (item, col) {
          if (col.field === 'filename') return item.filename;
          if (col.field === 'title')    return item.title;
          return (item.displayValues && item.displayValues[col.field]) || '';
        },

        isExcludeFilter: function (field) {
          return (this.filterDefs[field] && this.filterDefs[field].mode === 'exclude');
        },

        filterDefaultLabel: function (field) {
          var label = this.filterDefs[field] ? this.filterDefs[field].label : field;
          return this.isExcludeFilter(field) ? 'Exclude ' + label + ': None' : label + ': All';
        },

        onDialogSuccess: function () {
          this.loadResults();
          this.loadOptions();
        },

        triggerUpload: function () {
          var self = this;
          var uploadUrl = this.$panel.urls.api + '/pages/' + this.modelId.split('/').join('+') + '/files';

          var onError = function (file) {
            self.$panel.notification.error(file.error || 'Upload failed');
            self.$panel.events.off('file.upload.error', onError);
          };
          this.$panel.events.on('file.upload.error', onError);

          this.$panel.upload.pick({
            url: uploadUrl,
            accept: this.uploadTemplate === 'image' ? 'image/*' : '*',
            attributes: { template: this.uploadTemplate },
            multiple: false,
            on: {
              done: function (files) {
                self.$panel.events.off('file.upload.error', onError);
                if (files && files.length > 0 && files[0].link) {
                  var panelBase = (document.querySelector('base')?.href || '').replace(/\/$/, '');
                  window.location.href = panelBase + files[0].link;
                } else {
                  self.loadResults();
                  self.loadOptions();
                }
              }
            }
          });
        }
      },

      template: `
        <section class="k-section k-filteredfiles-section">

          <style>
            .k-filteredfiles-section .k-ff-item:hover { background: var(--color-gray-200) !important; }
          </style>

          <!-- Header -->
          <header class="k-section-header" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:0.75rem;">
            <h2 class="k-headline">{{ headline }}</h2>
            <k-button
              v-if="modelId"
              icon="upload"
              text="Add"
              size="sm"
              variant="filled"
              @click="triggerUpload"
            />
          </header>

          <!-- Filter bar: distinct lighter background to stand out from results -->
          <div style="background:var(--color-gray-100);border-radius:var(--rounded);padding:0.65rem 0.75rem;margin-bottom:0.75rem;">
            <div style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:center;">
              <input
                v-if="searchEnabled"
                type="text"
                v-model="search"
                @input="onSearchInput"
                placeholder="Search..."
                style="flex:1;min-width:160px;padding:0.4rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.875rem;background:var(--color-white);color:var(--color-text);"
              />
              <select
                v-for="field in filterFields"
                :key="field"
                v-model="active[field]"
                @change="onFilterChange"
                :style="'padding:0.4rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.875rem;background:var(--color-white);color:var(--color-text);cursor:pointer;' + (isExcludeFilter(field) && active[field] ? 'border-color:var(--color-negative,#c82829);' : '')"
              >
                <option value="">{{ filterDefaultLabel(field) }}</option>
                <option v-for="opt in (options[field] || [])" :key="opt.value" :value="opt.value">{{ opt.text }}</option>
              </select>
              <button
                v-if="hasActiveFilters || search"
                @click="resetFilters"
                style="padding:0.35rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.8rem;background:var(--color-white);color:var(--color-text-dimmed);cursor:pointer;"
              >Clear</button>
            </div>
          </div>

          <!-- Loading -->
          <div v-if="loading" style="padding:1rem 0;color:var(--color-text-dimmed);font-size:0.875rem;">Loading&hellip;</div>

          <!-- Results list -->
          <template v-else-if="items.length > 0">

            <!-- Column header row (only shown when there are sortable columns or multiple columns) -->
            <div v-if="columnDefs.length > 1 || sortOptions.length > 0" style="display:flex;align-items:center;padding:0.25rem 0.75rem 0.25rem 0;margin-bottom:0.15rem;">
              <div style="width:64px;flex-shrink:0;"></div>
              <div
                v-for="col in columnDefs"
                :key="col.field"
                :style="'flex:' + colFlex(col.width) + ';min-width:0;font-size:0.7rem;font-weight:600;color:var(--color-text-dimmed);text-transform:uppercase;letter-spacing:0.05em;padding:0 0.5rem;' + (isSortable(col.field) ? 'cursor:pointer;user-select:none;' : '')"
                @click="isSortable(col.field) && changeSort(col.field)"
              >
                {{ col.label }}<span v-if="isSortable(col.field)" style="opacity:0.5;margin-left:0.2rem;">{{ sortIcon(col.field) }}</span>
              </div>
            </div>

            <!-- Item cards -->
            <div style="display:flex;flex-direction:column;gap:0.25rem;">
              <div
                v-for="item in items"
                :key="item.id"
                class="k-ff-item"
                style="display:flex;align-items:stretch;background:var(--color-white);border-radius:var(--rounded);overflow:hidden;cursor:pointer;"
                @click="navigateTo(item.panelUrl)"
              >
                <!-- Thumbnail: flush left, full row height -->
                <div style="width:64px;flex-shrink:0;overflow:hidden;">
                  <div
                    :style="'width:64px;height:100%;min-height:56px;background-color:var(--color-gray-200);' + (item.thumbUrl ? 'background-image:url(' + JSON.stringify(item.thumbUrl) + ');background-size:cover;background-position:center;' : '')"
                  ></div>
                </div>
                <!-- Column cells -->
                <div
                  v-for="(col, idx) in columnDefs"
                  :key="col.field"
                  :style="'flex:' + colFlex(col.width) + ';min-width:0;display:flex;align-items:center;padding:0.75rem 0.75rem;font-size:0.875rem;overflow:hidden;'"
                >
                  <a v-if="idx === 0" :href="item.panelUrl" @click.stop
                     style="color:var(--color-text);text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ displayValue(item, col) }}</a>
                  <span v-else style="color:var(--color-text-dimmed);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">{{ displayValue(item, col) }}</span>
                </div>
              </div>
            </div>

            <!-- Pagination -->
            <div v-if="totalPages > 1" style="display:flex;align-items:center;gap:1rem;padding:0.75rem 0;font-size:0.875rem;">
              <button @click="goToPage(currentPage - 1)" :disabled="currentPage <= 1"
                      :style="'padding:0.35rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.8rem;background:transparent;cursor:pointer;opacity:' + (currentPage <= 1 ? '0.4' : '1') + ';'"
              >&larr; Prev</button>
              <span style="color:var(--color-text-dimmed);">Page {{ currentPage }} of {{ totalPages }} &middot; {{ total }} total</span>
              <button @click="goToPage(currentPage + 1)" :disabled="currentPage >= totalPages"
                      :style="'padding:0.35rem 0.65rem;border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.8rem;background:transparent;cursor:pointer;opacity:' + (currentPage >= totalPages ? '0.4' : '1') + ';'"
              >Next &rarr;</button>
            </div>
          </template>

          <!-- Empty state -->
          <k-empty v-else icon="image">
            No images found{{ hasActiveFilters || search ? ' matching the current filters' : '' }}.
          </k-empty>

        </section>
      `
    },

    translatedpages: {
      data: function () {
        return {
          translations: []
        }
      },
      created: async function () {
        try {
          const response = await this.load();
          this.translations = response.translations;
        } catch (error) {
          console.error("Failed to load translated pages section:", error);
        }
      },
      template: `
        <div v-if="translations.length > 0" style="margin-bottom: 1.5rem;">
          <section class="k-section k-translated-pages-section">
            <header class="k-section-header">
              <h2 class="k-headline">Translated versions</h2>
            </header>
            <div class="k-items" data-layout="list">
              <k-item
                v-for="t in translations"
                :key="t.code"
                :text="t.name"
                :info="t.code"
                :link="t.panelUrl"
                layout="list"
                :image="false"
              />
            </div>
          </section>
        </div>
      `
    },

    imagebankindexstats: {
      data: function () {
        return {
          headline: null,
          stats: null,
          rebuilding: false
        }
      },
      created: async function () {
        try {
          const response = await this.load();
          this.headline = response.headline;
          this.stats = response.stats;
        } catch (error) {
          console.error('Failed to load imageBank index stats:', error);
        }
      },
      methods: {
        rebuild: async function () {
          this.rebuilding = true;
          try {
            await this.$api.post('indexes/rebuild/imagebank');
            const response = await this.load();
            this.stats = response.stats;
          } catch (error) {
            this.$panel.notification.error('The image bank index could not be rebuilt: ' + error.message);
          } finally {
            this.rebuilding = false;
          }
        }
      },
      template: `
        <section class="k-section k-imagebankindexstats-section">
          <header class="k-section-header">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <div v-if="stats" style="padding: 0.75rem 0 0.5rem;">
            <div style="display: flex; align-items: center; gap: 1.5rem; margin-bottom: 0.75rem; padding: 0.75rem 1rem; background: var(--color-background); border-radius: var(--rounded);">
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                {{ stats.total_files }} files indexed
              </div>
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                {{ stats.total_taxa }} taxa linked
              </div>
              <div style="color: var(--color-text-dimmed); font-size: 0.875rem;">
                Last rebuilt: {{ stats.last_rebuild || 'Never' }}
              </div>
              <div style="margin-left: auto;">
                <button
                  @click="rebuild"
                  :disabled="rebuilding"
                  style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.4rem 0.75rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.8rem;"
                >
                  <span v-if="rebuilding" style="display: inline-block; width: 0.8rem; height: 0.8rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: spin 0.6s linear infinite;"></span>
                  {{ rebuilding ? 'Rebuilding...' : 'Rebuild' }}
                </button>
              </div>
            </div>
          </div>

          <k-empty v-else icon="image">
            Image bank index not yet built. Click Rebuild to create it.
            <button
              @click="rebuild"
              :disabled="rebuilding"
              style="display: inline-flex; align-items: center; gap: 0.3rem; margin-top: 0.75rem; padding: 0.4rem 0.75rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.8rem;"
            >
              <span v-if="rebuilding" style="display: inline-block; width: 0.8rem; height: 0.8rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: spin 0.6s linear infinite;"></span>
              {{ rebuilding ? 'Rebuilding...' : 'Rebuild' }}
            </button>
          </k-empty>

          <style>@keyframes spin { to { transform: rotate(360deg); } }</style>
        </section>
      `
    },

    styleguidecheck: {
      data: function () {
        return {
          headline: 'Style Guide Check',
          pageId: '',
          checking: false,
          report: '',
          error: ''
        };
      },

      created: async function () {
        try {
          var response = await this.load();
          this.headline = response.headline || this.headline;
          this.pageId   = response.pageId   || '';
        } catch (err) {
          console.error('styleguidecheck: failed to load section data', err);
        }
      },

      methods: {
        check: async function () {
          if (!this.pageId) {
            this.error = 'Could not determine the current page ID.';
            return;
          }
          this.checking = true;
          this.report   = '';
          this.error    = '';
          try {
            var result = await this.$api.post('style-guide/check', { pageId: this.pageId });
            if (result.error) {
              this.error = result.error;
            } else {
              this.report = result.report || '';
            }
          } catch (err) {
            this.error = 'Request failed: ' + (err && err.message ? err.message : String(err));
          } finally {
            this.checking = false;
          }
        },

        markdownToHtml: function (text) {
          return text
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
            .replace(/\*(.+?)\*/g, '<em>$1</em>')
            .replace(/^#### (.+)$/gm, '<h4 style="margin:0.75rem 0 0.25rem;font-size:0.85rem;font-weight:600;text-transform:uppercase;letter-spacing:0.05em;color:var(--color-text-dimmed)">$1</h4>')
            .replace(/^### (.+)$/gm, '<h3 style="margin:1rem 0 0.25rem;font-size:0.9rem;font-weight:700">$1</h3>')
            .replace(/^## (.+)$/gm, '<h2 style="margin:1.25rem 0 0.4rem;font-size:1rem;font-weight:700;border-bottom:1px solid var(--color-border);padding-bottom:0.25rem">$1</h2>')
            .replace(/^# (.+)$/gm, '<h1 style="margin:0 0 0.75rem;font-size:1.1rem;font-weight:700">$1</h1>')
            .replace(/^[-*] (.+)$/gm, '<li style="margin:0.15rem 0 0.15rem 1.25rem;list-style:disc">$1</li>')
            .replace(/(<li[^>]*>.*<\/li>\n?)+/g, function (m) { return '<ul style="margin:0.25rem 0">' + m + '</ul>'; })
            .replace(/\n\n+/g, '</p><p style="margin:0.5rem 0">')
            .replace(/\n/g, '<br>');
        }
      },

      template: `
        <section class="k-section k-styleguidecheck-section">
          <header class="k-section-header" style="margin-bottom:0.75rem">
            <h2 class="k-headline">{{ headline }}</h2>
          </header>

          <div style="margin-bottom:0.75rem;padding:0.5rem 0.75rem;background:var(--color-yellow-200,#fef9c3);border:1px solid var(--color-yellow-400,#facc15);border-radius:var(--rounded);font-size:0.8rem;color:var(--color-text)">
            <strong>Work in progress</strong> — this feature is experimental and results may not be fully accurate.
          </div>

          <div>
            <button
              @click="check"
              :disabled="checking"
              style="display:inline-flex;align-items:center;gap:0.4rem;padding:0.45rem 0.9rem;background:var(--color-black);color:var(--color-white);border:none;cursor:pointer;border-radius:var(--rounded);font-size:0.85rem;font-weight:500"
            >
              <span v-if="checking" style="display:inline-block;width:0.75rem;height:0.75rem;border:2px solid var(--color-white);border-top-color:transparent;border-radius:50%;animation:sgc-spin 0.6s linear infinite;flex-shrink:0"></span>
              {{ checking ? 'Checking…' : 'Check using style guide' }}
            </button>
          </div>

          <div v-if="error" style="margin-top:0.75rem;padding:0.6rem 0.75rem;background:var(--color-red-200,#fee2e2);border:1px solid var(--color-red-400,#f87171);border-radius:var(--rounded);font-size:0.85rem;color:var(--color-red-800,#991b1b)">
            {{ error }}
          </div>

          <div v-if="report" style="margin-top:0.75rem;padding:0.75rem 1rem;background:var(--color-background);border:1px solid var(--color-border);border-radius:var(--rounded);font-size:0.85rem;line-height:1.6">
            <p style="margin:0.5rem 0" v-html="markdownToHtml(report)"></p>
          </div>

          <style>@keyframes sgc-spin { to { transform: rotate(360deg); } }</style>
        </section>
      `
    }
  },

  viewButtons: {
    /**
     * "Add to my shortcuts" / "Remove from my shortcuts" on a page view
     * (kirby-base#75; PanelShortcuts::viewButton). Saves the tab being viewed,
     * so the shortcut opens on it. The label change is the visible feedback;
     * the persistent live region announces it to screen readers.
     */
    myshortcut: {
      props: {
        saved: Boolean,
        pageId: String,
        uuid: String,
        pageTitle: String,
        addText: String,
        removeText: String
      },
      data: function () {
        return { isSaved: this.saved, busy: false, status: '' };
      },
      watch: {
        saved: function (value) { this.isSaved = value; }
      },
      methods: {
        toggle: async function () {
          if (this.busy) { return; }
          this.busy = true;
          this.status = '';
          const title = this.pageTitle;
          try {
            if (this.isSaved) {
              await this.$api.post('kirby-base/shortcuts/remove', { uuid: this.uuid });
              this.isSaved = false;
              this.status = this.$t('kirby-base.shortcuts.removed', { title: title }, title + ' removed from your shortcuts');
            } else {
              const tab = new URLSearchParams(window.location.search).get('tab') || '';
              await this.$api.post('kirby-base/shortcuts/add', { page: this.pageId, tab: tab });
              this.isSaved = true;
              this.status = this.$t('kirby-base.shortcuts.added', { title: title }, title + ' added to your shortcuts');
            }
          } catch (error) {
            this.$panel.notification.error(error);
          } finally {
            this.busy = false;
          }
        }
      },
      template: `
        <div class="k-view-button k-myshortcut-view-button">
          <k-button
            variant="filled"
            size="sm"
            :icon="isSaved ? 'star-filled' : 'star'"
            :text="isSaved ? removeText : addText"
            :disabled="busy"
            :responsive="true"
            @click="toggle"
          />
          <span class="sr-only" aria-live="polite">{{ status }}</span>
        </div>
      `
    }
  },

  components: {
    'k-maintenance-view': {
      props: ['authorized', 'retentionDays', 'disk', 'tasks'],
      data: function () {
        return {
          currentTasks: this.tasks || [],
          currentDisk: this.disk,
          running: null,
          progress: null,
          refreshing: false,
          lastResult: null,
          // A chunked task's own account of how far it has got (MaintenanceRunResult::$note).
          note: null,
          // Each toggle task's checkbox (ToggleTask), by task key; unset means its default.
          toggles: {},
          deferredLoading: {}
        };
      },
      created: function () {
        // Expensive previews (media) arrive as deferred placeholders; fetch them lazily so
        // the dashboard itself renders immediately.
        this.loadDeferredPreviews();
      },
      computed: {
        diskReports: function () {
          if (!this.currentDisk) return [];
          return [
            { label: 'Disk free', value: this.currentDisk.freeHuman, icon: 'server' },
            { label: 'Disk total', value: this.currentDisk.totalHuman, icon: 'server' },
            { label: 'Used', value: this.currentDisk.usedPercent + '%', icon: 'chart' }
          ];
        },
        // Label of the task currently running, for the visually-hidden progress announcer.
        runningLabel: function () {
          var self = this;
          var task = (self.currentTasks || []).find(function (t) { return t.key === self.running; });
          return task ? task.label : 'Cleanup';
        }
      },
      methods: {
        // Re-fetch the preview counts + disk usage in place, so a run's effect shows
        // immediately without a full view reload (which would also drop keyboard focus).
        refresh: function () {
          var self = this;
          self.refreshing = true;
          return self.$api.get('maintenance/dashboard')
            .then(function (data) {
              if (data && data.tasks) {
                self.currentTasks = data.tasks;
                // Back to each checkbox's default (e.g. "Dry run" ticked) after a run.
                self.toggles = {};
                self.currentDisk = data.disk;
                self.loadDeferredPreviews();
              }
            })
            .catch(function (error) {
              console.error('Failed to refresh maintenance dashboard:', error);
            })
            .finally(function () {
              self.refreshing = false;
            });
        },
        // Fetch every deferred task's real preview from the time-limit-lifted endpoint.
        // On-demand tasks (OnDemandPreviewTask) wait for their Preview button instead.
        loadDeferredPreviews: function () {
          var self = this;
          (self.currentTasks || []).forEach(function (task) {
            if (task.deferred && !task.onDemand) self.loadPreview(task);
          });
        },
        loadPreview: function (task) {
          var self = this;
          self.$set(self.deferredLoading, task.key, true);
          self.$api.get('maintenance/preview', { key: task.key, retentionDays: self.retentionDays })
            .then(function (data) {
              // Mutate the existing (reactive) task object in place; deferred → false reveals counts.
              Object.assign(task, {
                items: data.items,
                bytes: data.bytes,
                humanBytes: data.humanBytes,
                sample: data.sample,
                // A placeholder has no wording yet: take the task's own summary lines too,
                // or a non-destructive task reads "Would free 0 B" after its preview.
                summary: data.summary,
                emptySummary: data.emptySummary,
                confirm: data.confirm,
                error: data.error,
                deferred: false
              });
            })
            .catch(function (error) {
              task.error = true;
              task.deferred = false;
              console.error('Failed to load preview for ' + task.key + ':', error);
            })
            .finally(function () {
              self.$set(self.deferredLoading, task.key, false);
            });
        },
        // Format a byte count the same way the PHP MaintenanceFilesystem::humanBytes does,
        // so the accumulated client-side total reads consistently with the previews.
        humanBytes: function (bytes) {
          if (bytes < 1024) return bytes + ' B';
          if (bytes < 1048576) return (Math.round(bytes / 1024 * 10) / 10) + ' KB';
          if (bytes < 1073741824) return (Math.round(bytes / 1048576 * 10) / 10) + ' MB';
          return (Math.round(bytes / 1073741824 * 100) / 100) + ' GB';
        },
        // Whether a task's checkbox is ticked: the admin's choice, else its default.
        toggleOn: function (task) {
          if (!task.toggle) return false;
          return Object.prototype.hasOwnProperty.call(this.toggles, task.key)
            ? this.toggles[task.key]
            : task.toggle.default;
        },
        setToggle: function (task, value) {
          this.$set(this.toggles, task.key, value);
        },
        // Run is held back while the checkbox is unticked and the task says why.
        toggleBlocked: function (task) {
          return !!(task.toggle && !this.toggleOn(task) && task.toggle.blockedOffReason);
        },
        // Run a task to completion. Blocking tasks (logs/cache/import) finish in one request
        // (done:true immediately); the chunked media task loops, feeding nextOffset back and
        // advancing a progress estimate against the previewed item count.
        runTask: async function (task) {
          var self = this;
          // An empty preview never reaches the confirm, so the item-count fallback below is never "0 item(s)".
          if (task.items === 0) return;
          if (this.toggleBlocked(task)) return;
          var msg = task.toggle
            ? (this.toggleOn(task) ? task.toggle.confirmOn : task.toggle.confirmOff)
            : task.confirm ? task.confirm : task.destructive === false
            ? ('Run "' + task.label + '"?\n\n' + (task.summary || (task.items + ' item(s)')) + '.\nNothing is deleted.')
            : ('Run the "' + task.label + '" cleanup?\n\n'
              + 'This will free about ' + task.humanBytes + ' (' + task.items + ' item(s)).\n'
              + 'This cannot be undone.');
          if (!window.confirm(msg)) return;

          self.running = task.key;
          self.progress = null;
          self.lastResult = null;
          self.note = null;

          var offset = 0;
          var totalReclaimed = 0;
          var totalProcessed = 0;
          var guard = 0;

          try {
            var done = false;
            while (!done) {
              if (++guard > 100000) throw new Error('Too many chunks; aborting to avoid a loop.');
              var payload = {
                key: task.key,
                retentionDays: self.retentionDays,
                offset: offset
              };
              if (task.toggle) payload.toggle = self.toggleOn(task);
              var res = await self.$api.post('maintenance/run', payload);
              totalProcessed += res.processed;
              totalReclaimed += res.reclaimedBytes;
              offset = res.nextOffset;
              done = res.done;
              // A task that reports its own progress replaces the estimated percentage.
              if (res.note) {
                self.note = res.note;
              } else if (task.items > 0) {
                self.progress = Math.min(100, Math.round(totalProcessed / task.items * 100));
              }
            }
            self.lastResult = self.note
              ? ('Done: "' + task.label + '". ' + self.note)
              : task.destructive === false
              ? ('Done: "' + task.label + '" (' + totalProcessed + ' item(s)).')
              : ('Freed ' + self.humanBytes(totalReclaimed)
                + ' from "' + task.label + '" (' + totalProcessed + ' item(s)).');
            // Refresh the previews so the just-cleaned task now reads "Nothing to reclaim".
            await self.refresh();
          } catch (error) {
            var detail = (error && error.message) ? error.message : 'The task could not be run.';
            self.lastResult = 'Error running "' + task.label + '": ' + detail;
          } finally {
            self.running = null;
            self.progress = null;
            self.note = null;
          }
        }
      },
      template: `
        <k-panel-inside class="k-maintenance-view">
          <k-header>
            Maintenance
            <template #buttons>
              <k-button
                icon="refresh"
                text="Refresh"
                size="sm"
                variant="filled"
                :disabled="refreshing || running !== null"
                @click="refresh"
              />
            </template>
          </k-header>

          <k-box
            v-if="!authorized"
            theme="negative"
            text="You must be an administrator to use the maintenance tools."
          />

          <template v-else>
            <k-text>
              Reclaim disk space by removing provably-dead data. Each task shows a dry-run
              preview first; nothing is deleted until you confirm. Retention window:
              {{ retentionDays }} days.
            </k-text>

            <k-stats
              v-if="currentDisk"
              :reports="diskReports"
              size="huge"
            />

            <k-text
              v-if="currentDisk && currentDisk.note"
              theme="help"
            >
              {{ currentDisk.note }}
            </k-text>

            <div role="status" aria-live="polite" aria-atomic="true">
              <k-box
                v-if="lastResult"
                theme="info"
                :text="lastResult"
              />
            </div>

            <!-- Visually-hidden announcer for run progress; polite so it never interrupts. -->
            <div
              role="status"
              aria-live="polite"
              aria-atomic="true"
              style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;"
            >
              {{ running !== null && note ? (runningLabel + ': ' + note) : (running !== null && progress !== null ? (runningLabel + ': ' + progress + ' percent complete') : '') }}
            </div>

            <div class="k-maintenance-tasks">
              <div
                v-for="task in currentTasks"
                :key="task.key"
                class="k-maintenance-task"
              >
                <div class="k-maintenance-task-info">
                  <h2>{{ task.label }}</h2>
                  <p class="k-maintenance-task-desc">{{ task.description }}</p>
                  <p class="k-maintenance-task-preview" role="status" aria-live="polite" aria-atomic="true">
                    <strong v-if="task.onDemand && task.deferred && !deferredLoading[task.key]">Not previewed yet: press Preview to see what it would do.</strong>
                    <strong v-else-if="task.deferred || deferredLoading[task.key]">Calculating…</strong>
                    <strong v-else-if="task.error" style="color: var(--color-negative);">Preview failed</strong>
                    <strong v-else-if="task.items === 0">{{ task.emptySummary || 'Nothing to reclaim' }}</strong>
                    <strong v-else>{{ task.summary || ('Would free ' + task.humanBytes + ' · ' + task.items + ' item(s)') }}</strong>
                  </p>
                  <div v-if="task.toggle" class="k-maintenance-task-toggle" style="margin-top: var(--spacing-2);">
                    <label :for="'k-maintenance-toggle-' + task.key" style="display: inline-flex; gap: var(--spacing-2); align-items: center; font-weight: var(--font-bold);">
                      <input
                        type="checkbox"
                        :id="'k-maintenance-toggle-' + task.key"
                        :checked="toggleOn(task)"
                        :disabled="running !== null"
                        :aria-describedby="'k-maintenance-toggle-help-' + task.key"
                        @change="setToggle(task, $event.target.checked)"
                      />
                      {{ task.toggle.label }}
                    </label>
                    <p :id="'k-maintenance-toggle-help-' + task.key" class="k-maintenance-task-desc" style="white-space: pre-line;">{{ task.toggle.help }}</p>
                    <p role="status" aria-live="polite" aria-atomic="true">
                      <strong v-if="toggleBlocked(task)">{{ task.toggle.blockedOffReason }}</strong>
                    </p>
                  </div>
                  <p v-if="running === task.key && note" class="k-maintenance-task-desc">{{ note }}</p>
                  <ul v-if="task.sample && task.sample.length" class="k-maintenance-sample">
                    <li v-for="(line, i) in task.sample" :key="i">{{ line }}</li>
                  </ul>
                </div>
                <div class="k-maintenance-task-action">
                  <k-button
                    v-if="task.onDemand"
                    icon="preview"
                    :text="task.deferred ? 'Preview' : 'Preview again'"
                    size="sm"
                    variant="filled"
                    :aria-label="(task.deferred ? 'Preview ' : 'Preview again: ') + task.label"
                    :disabled="deferredLoading[task.key] || running !== null"
                    @click="loadPreview(task)"
                  />
                  <k-button
                    :icon="running === task.key ? 'loader' : (task.icon || 'trash')"
                    :text="running === task.key ? (progress !== null ? ('Running ' + progress + '%') : 'Running…') : 'Run'"
                    size="sm"
                    variant="filled"
                    :theme="task.destructive === false ? 'info' : 'negative'"
                    :aria-label="running === task.key
                      ? ('Running ' + task.label + (progress !== null ? ' ' + progress + '%' : ''))
                      : (task.deferred || deferredLoading[task.key]
                        ? (task.onDemand && !deferredLoading[task.key]
                          ? ('Preview ' + task.label + ' before running it')
                          : ('Calculating ' + task.label + ' preview, please wait'))
                        : (task.items === 0 ? ((task.emptySummary || 'Nothing to reclaim') + ' for ' + task.label) : ('Run ' + task.label + (task.destructive === false ? ' (nothing is deleted)' : ' cleanup'))))"
                    :disabled="task.deferred || deferredLoading[task.key] || task.items === 0 || task.error || running !== null || toggleBlocked(task)"
                    @click="runTask(task)"
                  />
                </div>
              </div>
            </div>

            <k-empty
              v-if="currentTasks.length === 0"
              icon="trash"
            >
              No maintenance tasks are registered.
            </k-empty>
          </template>
        </k-panel-inside>
      `
    },

    'k-site-stats-view': {
      props: ['configured', 'notice', 'updated', 'periods', 'aiMonths', 'crawlerAudiences', 'robotsUrl', 'fathomUrl', 'cloudflare', 'events'],
      data: function () {
        return {
          current: {
            notice: this.notice,
            updated: this.updated,
            periods: this.periods || [],
            aiMonths: this.aiMonths || [],
            crawlerAudiences: this.crawlerAudiences || [],
            cloudflare: this.cloudflare || { configured: false, notice: '', months: [] },
            events: this.events || { names: [], notice: '', months: [] }
          },
          refreshing: false,
          // the latest finished month, if there is one
          crawlerSelected: ((this.cloudflare || {}).months || []).length > 1 ? 1 : 0,
          // the latest finished month, if there is one
          selected: (this.aiMonths || []).length > 1 ? 1 : 0
        }
      },
      computed: {
        month: function () {
          return this.current.aiMonths[this.selected] || null;
        },
        periodReports: function () {
          const icons = { 'Today': 'clock', 'This month': 'calendar', 'This year': 'chart' };
          const self = this;
          return this.current.periods.map(function (p) {
            return {
              label: p.label + ': visitors',
              value: self.n(p.visitors),
              info: self.n(p.pageviews) + ' page views',
              icon: icons[p.label] || 'users',
              theme: 'info'
            };
          });
        },
        monthReports: function () {
          const m = this.month;
          if (!m) {
            return [];
          }
          return [
            { label: 'From AI tools', value: this.n(m.aiVisitsByDomain), info: m.aiSharePercent + '% of ' + this.n(m.totalVisits) + ' visits', icon: 'ai', theme: m.aiVisitsByDomain > 0 ? 'positive' : 'passive' },
            { label: "Fathom's AI count", value: this.n(m.aiVisitsByFathom), info: this.n(m.chatGptTaggedVisits) + ' tagged by ChatGPT', icon: 'ai', theme: 'passive' },
            { label: 'From search engines', value: this.n(m.searchVisitsTotal), info: 'for comparison', icon: 'search', theme: 'info' }
          ];
        },
        crawlerMonth: function () {
          return this.current.cloudflare.months[this.crawlerSelected] || null;
        },
        maxShare: function () {
          return Math.max.apply(null, this.current.aiMonths.map(function (m) { return Number(m.aiSharePercent) || 0; }).concat([0.0001]));
        }
      },
      methods: {
        refresh: async function () {
          this.refreshing = true;
          try {
            const data = await this.$api.post('site-stats/refresh');
            this.current = {
              notice: data.notice,
              updated: data.updated,
              periods: data.periods || [],
              aiMonths: data.aiMonths || [],
              crawlerAudiences: data.crawlerAudiences || [],
              cloudflare: data.cloudflare || { configured: false, notice: '', months: [] },
              events: data.events || { names: [], notice: '', months: [] }
            };
          } catch (error) {
            this.$panel.notification.error('The stats could not be refreshed: ' + error.message);
          } finally {
            this.refreshing = false;
          }
        },
        n: function (value) {
          return Number(value || 0).toLocaleString('en-GB');
        },
        pounds: function (pence) {
          return '£' + (Number(pence || 0) / 100).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },
        eventFor: function (month, name) {
          return (month.events || []).find(function (e) { return e.name === name; }) || { completions: 0, value: 0 };
        },
        monthLabel: function (value) {
          const parts = String(value).split('-');
          return new Date(Number(parts[0]), Number(parts[1]) - 1, 1)
            .toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
        },
        entries: function (map) {
          return Object.keys(map || {}).map(function (key) { return { name: key, visits: map[key] }; });
        },
        traffic: function (key) {
          const m = this.crawlerMonth;
          return m && m.audiences && m.audiences[key]
            ? m.audiences[key]
            : { requests: 0, blockedByCloudflare: 0, refusedByServer: 0, againstRobots: 0, unverified: 0 };
        },
        perVisit: function (c) {
          if (!c.crawls) {
            return '–';
          }
          if (!c.visits) {
            return 'no visits';
          }
          return '1 visit per ' + this.n(Math.round(c.crawls / c.visits)) + ' requests';
        },
        decisionClass: function (a) {
          if (a.decision.indexOf('To decide') === 0) {
            return 'is-undecided';
          }
          return a.open ? 'is-open' : 'is-closed';
        }
      },
      template: `
        <k-panel-inside class="k-site-stats-view">
          <k-header>
            Stats
            <template #buttons>
              <k-button
                v-if="fathomUrl"
                :link="fathomUrl"
                target="_blank"
                icon="open"
                text="See more on the Fathom dashboard"
                size="sm"
                variant="filled"
              />
              <k-button
                v-if="configured"
                icon="refresh"
                :text="refreshing ? 'Refreshing…' : 'Refresh'"
                size="sm"
                variant="filled"
                :disabled="refreshing"
                @click="refresh"
              />
            </template>
          </k-header>

          <k-text v-if="current.updated" theme="help">Fathom figures as of {{ current.updated }}.</k-text>
          <k-box v-if="current.notice" theme="notice" :text="current.notice" />

          <!-- Visitors and page views -->
          <section v-if="current.periods.length" class="k-site-stats-section">
            <h2><k-icon type="users" /> Visitors and page views</h2>
            <k-stats :reports="periodReports" size="huge" />
          </section>

          <!-- Outcomes: the site's Fathom events (bsbi-web #1022) -->
          <section v-if="current.events.names.length" class="k-site-stats-section k-site-stats-card">
            <h2><k-icon type="check" /> Outcomes</h2>
            <p class="k-site-stats-help">Purchases, bookings and other outcomes the site records as Fathom events, with their value. Sent from visitors' browsers, so a floor: visitors who block Fathom aren't counted.</p>
            <k-box v-if="current.events.notice" theme="negative" :text="current.events.notice" />
            <div v-else-if="current.events.months.length" class="k-site-stats-table-wrap">
              <table class="k-site-stats-table">
                <caption class="sr-only">Outcomes by month</caption>
                <thead>
                  <tr>
                    <th scope="col">Event</th>
                    <th v-for="m in current.events.months" :key="m.month" scope="col" class="is-num">
                      {{ monthLabel(m.month) }}<span v-if="m.partial" class="k-site-stats-dim"> (so far)</span>
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="name in current.events.names" :key="name">
                    <th scope="row">{{ name }}</th>
                    <td v-for="m in current.events.months" :key="m.month" class="is-num">
                      <strong>{{ n(eventFor(m, name).completions) }}</strong>
                      <span v-if="eventFor(m, name).value" class="k-site-stats-dim"> · {{ pounds(eventFor(m, name).value) }}</span>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>

          <!-- Visits from AI tools -->
          <section v-if="current.aiMonths.length" class="k-site-stats-section k-site-stats-card">
            <h2><k-icon type="ai" /> Visits from AI tools</h2>
            <p class="k-site-stats-help">People who clicked through from an AI tool's answer. A floor, not a total: clicks from AI apps often arrive with no referrer. Select a month for its detail.</p>
            <div class="k-site-stats-table-wrap">
              <table class="k-site-stats-table">
                <thead>
                  <tr>
                    <th>Month</th>
                    <th class="is-num">All visits</th>
                    <th class="is-num">From AI tools</th>
                    <th>Share</th>
                    <th class="is-num">Fathom's AI count</th>
                    <th class="is-num">ChatGPT-tagged</th>
                    <th class="is-num">From search engines</th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="(m, i) in current.aiMonths"
                    :key="m.month"
                    :class="{ 'is-selected': i === selected }"
                    tabindex="0"
                    @click="selected = i"
                    @keydown.enter="selected = i"
                  >
                    <td>{{ monthLabel(m.month) }}<span v-if="m.partial" class="k-site-stats-dim"> (so far)</span></td>
                    <td class="is-num">{{ n(m.totalVisits) }}</td>
                    <td class="is-num"><strong>{{ n(m.aiVisitsByDomain) }}</strong></td>
                    <td>
                      <span class="k-site-stats-bar"><span :style="{ width: (Number(m.aiSharePercent) / maxShare * 100) + '%' }"></span></span>
                      {{ m.aiSharePercent }}%
                    </td>
                    <td class="is-num">{{ n(m.aiVisitsByFathom) }}</td>
                    <td class="is-num">{{ n(m.chatGptTaggedVisits) }}</td>
                    <td class="is-num">{{ n(m.searchVisitsTotal) }}</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <template v-if="month">
              <h3 class="k-site-stats-month">{{ monthLabel(month.month) }}<span v-if="month.partial" class="k-site-stats-dim"> (so far)</span></h3>
              <k-stats :reports="monthReports" />
              <div class="k-site-stats-detail">
                <div>
                  <h4>By AI tool</h4>
                  <div v-for="row in entries(month.aiDomainVisits)" :key="row.name" class="k-site-stats-row" :class="{ 'is-zero': !row.visits }">
                    <span>{{ row.name }}</span><span>{{ n(row.visits) }}</span>
                  </div>
                </div>
                <div>
                  <h4>Fathom's AI classification</h4>
                  <div v-for="row in entries(month.aiSourceVisits)" :key="row.name" class="k-site-stats-row">
                    <span>{{ row.name }}</span><span>{{ n(row.visits) }}</span>
                  </div>
                  <p v-if="!entries(month.aiSourceVisits).length" class="k-site-stats-dim">None recorded</p>
                </div>
                <div>
                  <h4>Pages AI visitors land on</h4>
                  <div v-for="row in entries(month.aiLandingPages)" :key="row.name" class="k-site-stats-row">
                    <span class="is-path">{{ row.name }}</span><span>{{ n(row.visits) }}</span>
                  </div>
                  <p v-if="!entries(month.aiLandingPages).length" class="k-site-stats-dim">None recorded</p>
                </div>
              </div>
            </template>
          </section>

          <!-- AI crawlers -->
          <section v-if="current.crawlerAudiences.length" class="k-site-stats-section k-site-stats-card">
            <h2><k-icon type="shield" /> AI crawlers</h2>
            <p class="k-site-stats-help">What the site's robots.txt asks each kind of crawler. Crawlers don't run Fathom, so their visits aren't counted above; Cloudflare sees them. Set in the 'crawlers' config option; pages can override in their AI access tab.</p>
            <k-box v-if="current.cloudflare.notice" theme="notice" :text="current.cloudflare.notice" />
            <div v-if="current.cloudflare.months.length" class="k-site-stats-months">
              <k-button
                v-for="(m, i) in current.cloudflare.months"
                :key="m.month"
                :text="monthLabel(m.month) + (m.partial ? ' (so far)' : '')"
                size="sm"
                :variant="i === crawlerSelected ? 'filled' : 'dimmed'"
                :theme="i === crawlerSelected ? 'info' : null"
                @click="crawlerSelected = i"
              />
            </div>
            <p v-if="crawlerMonth" class="k-site-stats-help">
              Requests from Cloudflare, saved daily: {{ crawlerMonth.daysCovered }} of {{ crawlerMonth.daysInMonth }} day(s) saved for this month.
              <span v-if="crawlerMonth.incompleteDays.length"> {{ crawlerMonth.incompleteDays.length }} day(s) hit Cloudflare's row limit, so the figures for them are too low.</span>
              Figures count only requests Cloudflare verified as that crawler. "Unverified" requests used a crawler's name without being verified: mostly scanners pretending to be Googlebot and the like, though some genuine crawlers aren't on Cloudflare's verified list.
            </p>
            <div class="k-site-stats-table-wrap">
              <table class="k-site-stats-table">
                <thead>
                  <tr>
                    <th>Audience</th>
                    <th>Site decision</th>
                    <th class="is-num">Known bots</th>
                    <template v-if="crawlerMonth">
                      <th class="is-num">Requests</th>
                      <th class="is-num">Fetched against robots.txt</th>
                      <th class="is-num">Blocked by Cloudflare</th>
                      <th class="is-num" title="Refused by the web server itself, such as the hosting company's firewall">Refused by the server</th>
                      <th class="is-num" title="Requests using a crawler's name that Cloudflare couldn't verify">Unverified</th>
                    </template>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="a in current.crawlerAudiences" :key="a.key">
                    <td class="is-label">{{ a.label }}</td>
                    <td><span class="k-site-stats-pill" :class="decisionClass(a)">{{ a.decision }}</span></td>
                    <td class="is-num">{{ a.bots }}</td>
                    <template v-if="crawlerMonth">
                      <td class="is-num">{{ n(traffic(a.key).requests) }}</td>
                      <td class="is-num"><span :class="{ 'k-site-stats-warn': traffic(a.key).againstRobots > 0 }">{{ n(traffic(a.key).againstRobots) }}</span></td>
                      <td class="is-num">{{ n(traffic(a.key).blockedByCloudflare) }}</td>
                      <td class="is-num"><span :class="{ 'k-site-stats-warn': a.open && traffic(a.key).refusedByServer > 0 }">{{ n(traffic(a.key).refusedByServer) }}</span></td>
                      <td class="is-num k-site-stats-dim">{{ n(traffic(a.key).unverified) }}</td>
                    </template>
                  </tr>
                </tbody>
              </table>
            </div>

            <div v-if="crawlerMonth" class="k-site-stats-detail">
              <div>
                <h4>Crawlers</h4>
                <div v-for="(b, token) in crawlerMonth.bots" :key="token" class="k-site-stats-row">
                  <span>{{ token }}</span><span>{{ n(b.requests) }}<span v-if="b.refusedByServer" class="k-site-stats-dim"> · {{ n(b.refusedByServer) }} refused by server</span><span v-if="b.againstRobots" class="k-site-stats-warn"> · {{ n(b.againstRobots) }} against robots.txt</span></span>
                </div>
                <p v-if="!Object.keys(crawlerMonth.bots).length" class="k-site-stats-dim">None recorded</p>
              </div>
              <div>
                <h4>Pages fetched against robots.txt</h4>
                <div v-for="row in entries(crawlerMonth.pagesAgainstRobots)" :key="row.name" class="k-site-stats-row">
                  <span class="is-path">{{ row.name }}</span><span>{{ n(row.visits) }}</span>
                </div>
                <p v-if="!entries(crawlerMonth.pagesAgainstRobots).length" class="k-site-stats-dim">None recorded</p>
              </div>
              <div>
                <h4>Crawls per click-through</h4>
                <div v-for="c in crawlerMonth.companies" :key="c.name" class="k-site-stats-row" :class="{ 'is-zero': !c.crawls }">
                  <span>{{ c.name }}</span><span>{{ perVisit(c) }}</span>
                </div>
                <p class="k-site-stats-dim">Requests from each company's crawlers, against visitors from its AI tool (Fathom).</p>
              </div>
            </div>
            <k-button :link="robotsUrl" target="_blank" icon="open" text="View robots.txt" size="sm" variant="filled" class="k-site-stats-robots" />
          </section>
        </k-panel-inside>
      `
    },
    'k-index-stats-view': {
      props: ['searchStats', 'contentIndexes', 'imageBankStats', 'fileLinkStats'],
      data: function () {
        return {
          currentSearchStats: this.searchStats,
          currentContentIndexes: this.contentIndexes,
          currentImageBankStats: this.imageBankStats,
          currentFileLinkStats: this.fileLinkStats,
          rebuilding: null,
          shownRecords: {},
          recordData: {},
          loadingRecords: {}
        }
      },
      methods: {
        rebuild: async function (type, name) {
          this.rebuilding = type === 'content' ? name : type;
          try {
            if (type === 'search') {
              await this.$api.post('indexes/rebuild/search');
              const res = await fetch('/search-stats');
              this.currentSearchStats = await res.json();
            } else if (type === 'content') {
              await this.$api.post('indexes/rebuild/content', { name: name });
              const res = await fetch('/content-index-stats');
              this.currentContentIndexes = await res.json();
            } else if (type === 'imagebank') {
              await this.$api.post('indexes/rebuild/imagebank');
              const res = await fetch('/imagebank-index-stats');
              this.currentImageBankStats = await res.json();
            } else if (type === 'filelinks') {
              await this.$api.post('indexes/rebuild/filelinks');
              const res = await fetch('/filelinks-index-stats');
              this.currentFileLinkStats = await res.json();
            }
          } catch (error) {
            this.$panel.notification.error('The index could not be rebuilt: ' + error.message);
          } finally {
            this.rebuilding = null;
          }
        },

        toggleRecords: async function (key, type, name) {
          if (this.shownRecords[key]) {
            this.shownRecords = Object.assign({}, this.shownRecords, { [key]: false });
            this.recordData   = Object.assign({}, this.recordData,   { [key]: null });
          } else {
            await this.fetchRecords(key, type, name, 1);
            this.shownRecords = Object.assign({}, this.shownRecords, { [key]: true });
          }
        },

        fetchRecords: async function (key, type, name, page) {
          this.loadingRecords = Object.assign({}, this.loadingRecords, { [key]: true });
          try {
            var url;
            if (type === 'search') {
              url = '/search-index-records?page=' + page;
            } else if (type === 'content') {
              url = '/content-index-records?name=' + encodeURIComponent(name) + '&page=' + page;
            } else {
              url = '/imagebank-index-records?page=' + page;
            }
            var res = await fetch(url);
            if (!res.ok) {
              throw new Error('HTTP ' + res.status + ' fetching ' + url);
            }
            var data = await res.json();
            this.recordData = Object.assign({}, this.recordData, { [key]: data });
          } catch (e) {
            console.error('Failed to fetch index records:', e);
          } finally {
            this.loadingRecords = Object.assign({}, this.loadingRecords, { [key]: false });
          }
        },

        goToPage: async function (key, type, name, page) {
          await this.fetchRecords(key, type, name, page);
        }
      },
      template: `
        <k-panel-inside class="k-index-stats-view">
          <k-header>Indexes</k-header>
          <style>@keyframes k-idx-spin { to { transform: rotate(360deg); } }</style>

          <div style="display: flex; flex-direction: column; gap: 1rem; padding: 1.5rem 0;">

            <!-- Search Index -->
            <div style="background: var(--color-background); border-radius: var(--rounded); padding: 1.25rem;">
              <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
                <h2 style="font-size: 0.9rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-dimmed); min-width: 120px; margin: 0;">Search Index</h2>
                <span v-if="currentSearchStats" style="font-size: 0.85rem; color: var(--color-text-dimmed);">{{ currentSearchStats.total_pages }} pages &middot; Last rebuilt: {{ currentSearchStats.last_rebuild || 'Never' }}</span>
                <span v-else style="font-size: 0.85rem; color: var(--color-text-dimmed);">Not yet built</span>
                <div style="margin-left: auto; display: flex; gap: 0.5rem; flex-shrink: 0;">
                  <button
                    v-if="currentSearchStats"
                    @click="toggleRecords('search', 'search', null)"
                    :disabled="loadingRecords['search']"
                    style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: transparent; color: var(--color-text); border: 1px solid var(--color-border); cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                  >
                    <span v-if="loadingRecords['search']" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid currentColor; border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                    {{ shownRecords['search'] ? 'Hide' : 'Show' }}
                  </button>
                  <button
                    @click="rebuild('search')"
                    :disabled="rebuilding !== null"
                    style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                    :style="{ opacity: rebuilding !== null && rebuilding !== 'search' ? '0.4' : '1' }"
                  >
                    <span v-if="rebuilding === 'search'" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                    {{ rebuilding === 'search' ? 'Rebuilding...' : 'Rebuild' }}
                  </button>
                </div>
              </div>
              <div v-if="shownRecords['search'] && recordData['search']" style="margin-top: 1rem; overflow-x: auto;">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                  <thead>
                    <tr style="border-bottom: 2px solid var(--color-border);">
                      <th v-for="col in recordData['search'].columns" :key="col" style="text-align: left; padding: 0.4rem 0.5rem; color: var(--color-text-dimmed); font-weight: 600; white-space: nowrap;">{{ col }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, i) in recordData['search'].rows" :key="i" style="border-bottom: 1px solid var(--color-border);">
                      <td v-for="col in recordData['search'].columns" :key="col" style="padding: 0.4rem 0.5rem; max-width: 300px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ row[col] }}</td>
                    </tr>
                  </tbody>
                </table>
                <div v-if="recordData['search'].totalPages > 1" style="display: flex; align-items: center; gap: 1rem; padding: 0.5rem 0; font-size: 0.8rem; color: var(--color-text-dimmed);">
                  <button @click="goToPage('search', 'search', null, recordData['search'].page - 1)" :disabled="recordData['search'].page <= 1" style="padding: 0.25rem 0.5rem; border: 1px solid var(--color-border); border-radius: var(--rounded); background: transparent; cursor: pointer; font-size: 0.75rem;" :style="{ opacity: recordData['search'].page <= 1 ? '0.4' : '1' }">&larr; Prev</button>
                  <span>Page {{ recordData['search'].page }} of {{ recordData['search'].totalPages }} &middot; {{ recordData['search'].total }} total</span>
                  <button @click="goToPage('search', 'search', null, recordData['search'].page + 1)" :disabled="recordData['search'].page >= recordData['search'].totalPages" style="padding: 0.25rem 0.5rem; border: 1px solid var(--color-border); border-radius: var(--rounded); background: transparent; cursor: pointer; font-size: 0.75rem;" :style="{ opacity: recordData['search'].page >= recordData['search'].totalPages ? '0.4' : '1' }">Next &rarr;</button>
                </div>
              </div>
            </div>

            <!-- Content Indexes -->
            <template v-if="currentContentIndexes && currentContentIndexes.length > 0">
              <div v-for="idx in currentContentIndexes" :key="idx.name" style="background: var(--color-background); border-radius: var(--rounded); padding: 1.25rem;">
                <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
                  <h2 style="font-size: 0.9rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-dimmed); min-width: 120px; margin: 0;">{{ idx.name }}</h2>
                  <span style="font-size: 0.85rem; color: var(--color-text-dimmed);">{{ idx.total_rows }} rows &middot; Last rebuilt: {{ idx.last_rebuild || 'Never' }}</span>
                  <div style="margin-left: auto; display: flex; gap: 0.5rem; flex-shrink: 0;">
                    <button
                      @click="toggleRecords('content:' + idx.name, 'content', idx.name)"
                      :disabled="loadingRecords['content:' + idx.name]"
                      style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: transparent; color: var(--color-text); border: 1px solid var(--color-border); cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                    >
                      <span v-if="loadingRecords['content:' + idx.name]" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid currentColor; border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                      {{ shownRecords['content:' + idx.name] ? 'Hide' : 'Show' }}
                    </button>
                    <button
                      @click="rebuild('content', idx.name)"
                      :disabled="rebuilding !== null"
                      style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                      :style="{ opacity: rebuilding !== null && rebuilding !== idx.name ? '0.4' : '1' }"
                    >
                      <span v-if="rebuilding === idx.name" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                      {{ rebuilding === idx.name ? 'Rebuilding...' : 'Rebuild' }}
                    </button>
                  </div>
                </div>
                <div v-if="shownRecords['content:' + idx.name] && recordData['content:' + idx.name]" style="margin-top: 1rem; overflow-x: auto;">
                  <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                    <thead>
                      <tr style="border-bottom: 2px solid var(--color-border);">
                        <th v-for="col in recordData['content:' + idx.name].columns" :key="col" style="text-align: left; padding: 0.4rem 0.5rem; color: var(--color-text-dimmed); font-weight: 600; white-space: nowrap;">{{ col }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr v-for="(row, i) in recordData['content:' + idx.name].rows" :key="i" style="border-bottom: 1px solid var(--color-border);">
                        <td v-for="col in recordData['content:' + idx.name].columns" :key="col" style="padding: 0.4rem 0.5rem; max-width: 300px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ row[col] }}</td>
                      </tr>
                    </tbody>
                  </table>
                  <div v-if="recordData['content:' + idx.name].totalPages > 1" style="display: flex; align-items: center; gap: 1rem; padding: 0.5rem 0; font-size: 0.8rem; color: var(--color-text-dimmed);">
                    <button @click="goToPage('content:' + idx.name, 'content', idx.name, recordData['content:' + idx.name].page - 1)" :disabled="recordData['content:' + idx.name].page <= 1" style="padding: 0.25rem 0.5rem; border: 1px solid var(--color-border); border-radius: var(--rounded); background: transparent; cursor: pointer; font-size: 0.75rem;" :style="{ opacity: recordData['content:' + idx.name].page <= 1 ? '0.4' : '1' }">&larr; Prev</button>
                    <span>Page {{ recordData['content:' + idx.name].page }} of {{ recordData['content:' + idx.name].totalPages }} &middot; {{ recordData['content:' + idx.name].total }} total</span>
                    <button @click="goToPage('content:' + idx.name, 'content', idx.name, recordData['content:' + idx.name].page + 1)" :disabled="recordData['content:' + idx.name].page >= recordData['content:' + idx.name].totalPages" style="padding: 0.25rem 0.5rem; border: 1px solid var(--color-border); border-radius: var(--rounded); background: transparent; cursor: pointer; font-size: 0.75rem;" :style="{ opacity: recordData['content:' + idx.name].page >= recordData['content:' + idx.name].totalPages ? '0.4' : '1' }">Next &rarr;</button>
                  </div>
                </div>
              </div>
            </template>
            <div v-else style="background: var(--color-background); border-radius: var(--rounded); padding: 1.25rem;">
              <k-empty icon="table">No content indexes registered</k-empty>
            </div>

            <!-- Image Bank Index -->
            <div style="background: var(--color-background); border-radius: var(--rounded); padding: 1.25rem;">
              <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
                <h2 style="font-size: 0.9rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-dimmed); min-width: 120px; margin: 0;">Image Bank Index</h2>
                <span v-if="currentImageBankStats" style="font-size: 0.85rem; color: var(--color-text-dimmed);">{{ currentImageBankStats.total_files }} files &middot; {{ currentImageBankStats.total_taxa }} taxa &middot; Last rebuilt: {{ currentImageBankStats.last_rebuild || 'Never' }}</span>
                <span v-else style="font-size: 0.85rem; color: var(--color-text-dimmed);">Not yet built</span>
                <div style="margin-left: auto; display: flex; gap: 0.5rem; flex-shrink: 0;">
                  <button
                    v-if="currentImageBankStats"
                    @click="toggleRecords('imagebank', 'imagebank', null)"
                    :disabled="loadingRecords['imagebank']"
                    style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: transparent; color: var(--color-text); border: 1px solid var(--color-border); cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                  >
                    <span v-if="loadingRecords['imagebank']" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid currentColor; border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                    {{ shownRecords['imagebank'] ? 'Hide' : 'Show' }}
                  </button>
                  <button
                    @click="rebuild('imagebank')"
                    :disabled="rebuilding !== null"
                    style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                    :style="{ opacity: rebuilding !== null && rebuilding !== 'imagebank' ? '0.4' : '1' }"
                  >
                    <span v-if="rebuilding === 'imagebank'" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                    {{ rebuilding === 'imagebank' ? 'Rebuilding...' : 'Rebuild' }}
                  </button>
                </div>
              </div>
              <div v-if="shownRecords['imagebank'] && recordData['imagebank']" style="margin-top: 1rem; overflow-x: auto;">
                <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                  <thead>
                    <tr style="border-bottom: 2px solid var(--color-border);">
                      <th v-for="col in recordData['imagebank'].columns" :key="col" style="text-align: left; padding: 0.4rem 0.5rem; color: var(--color-text-dimmed); font-weight: 600; white-space: nowrap;">{{ col }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, i) in recordData['imagebank'].rows" :key="i" style="border-bottom: 1px solid var(--color-border);">
                      <td v-for="col in recordData['imagebank'].columns" :key="col" style="padding: 0.4rem 0.5rem; max-width: 300px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ row[col] }}</td>
                    </tr>
                  </tbody>
                </table>
                <div v-if="recordData['imagebank'].totalPages > 1" style="display: flex; align-items: center; gap: 1rem; padding: 0.5rem 0; font-size: 0.8rem; color: var(--color-text-dimmed);">
                  <button @click="goToPage('imagebank', 'imagebank', null, recordData['imagebank'].page - 1)" :disabled="recordData['imagebank'].page <= 1" style="padding: 0.25rem 0.5rem; border: 1px solid var(--color-border); border-radius: var(--rounded); background: transparent; cursor: pointer; font-size: 0.75rem;" :style="{ opacity: recordData['imagebank'].page <= 1 ? '0.4' : '1' }">&larr; Prev</button>
                  <span>Page {{ recordData['imagebank'].page }} of {{ recordData['imagebank'].totalPages }} &middot; {{ recordData['imagebank'].total }} total</span>
                  <button @click="goToPage('imagebank', 'imagebank', null, recordData['imagebank'].page + 1)" :disabled="recordData['imagebank'].page >= recordData['imagebank'].totalPages" style="padding: 0.25rem 0.5rem; border: 1px solid var(--color-border); border-radius: var(--rounded); background: transparent; cursor: pointer; font-size: 0.75rem;" :style="{ opacity: recordData['imagebank'].page >= recordData['imagebank'].totalPages ? '0.4' : '1' }">Next &rarr;</button>
                </div>
              </div>
            </div>

            <!-- File-Link (reverse-link) Index -->
            <div style="background: var(--color-background); border-radius: var(--rounded); padding: 1.25rem;">
              <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: wrap;">
                <h2 style="font-size: 0.9rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-dimmed); min-width: 120px; margin: 0;">File Links</h2>
                <span v-if="currentFileLinkStats" style="font-size: 0.85rem; color: var(--color-text-dimmed);">{{ currentFileLinkStats.total_files }} files &middot; {{ currentFileLinkStats.total_links }} links across {{ currentFileLinkStats.total_pages }} pages &middot; Last rebuilt: {{ currentFileLinkStats.last_rebuild || 'Never' }}</span>
                <span v-else style="font-size: 0.85rem; color: var(--color-text-dimmed);">Not yet built</span>
                <div style="margin-left: auto; display: flex; gap: 0.5rem; flex-shrink: 0;">
                  <button
                    @click="rebuild('filelinks')"
                    :disabled="rebuilding !== null"
                    style="display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; background: var(--color-black); color: var(--color-white); border: none; cursor: pointer; border-radius: var(--rounded); font-size: 0.75rem;"
                    :style="{ opacity: rebuilding !== null && rebuilding !== 'filelinks' ? '0.4' : '1' }"
                  >
                    <span v-if="rebuilding === 'filelinks'" style="display: inline-block; width: 0.65rem; height: 0.65rem; border: 2px solid var(--color-white); border-top-color: transparent; border-radius: 50%; animation: k-idx-spin 0.6s linear infinite;"></span>
                    {{ rebuilding === 'filelinks' ? 'Rebuilding...' : 'Rebuild' }}
                  </button>
                </div>
              </div>
            </div>

          </div>
        </k-panel-inside>
      `
    }
  }
});
