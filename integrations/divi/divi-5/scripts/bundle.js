(function () {
  if (!window.divi || !window.divi.moduleLibrary || !window.vendor || !window.vendor.React) {
    return;
  }

  var React = window.vendor.React;
  var hooks = window.vendor.wp && window.vendor.wp.hooks;
  var moduleLibrary = window.divi.moduleLibrary;
  var diviModule = window.divi.module || {};
  var ModuleContainer = diviModule.ModuleContainer;

  if (!hooks || !moduleLibrary.registerModule) {
    return;
  }

  var metadata = {
    name: 'igd/google-drive-modules',
    d4Shortcode: 'igd_shortcodes',
    title: 'Google Drive Modules',
    titles: 'Google Drive Modules',
    moduleIcon: 'igd/google-drive-modules',
    moduleClassName: 'igd_divi_5_google_drive_modules',
    moduleOrderClassName: 'igd_divi_5_google_drive_modules',
    category: 'module',
    attributes: {
      module: {
        type: 'object',
        selector: '{{selector}}',
        default: {
          meta: {
            adminLabel: {
              desktop: {
                value: 'Google Drive Modules'
              }
            }
          }
        }
      },
      shortcodeId: {
        type: 'object',
        selector: '{{selector}} .igd-divi-5-module-id',
        settings: {
          innerContent: {
            groupType: 'group-item',
            item: {
              groupSlug: 'mainContent',
              priority: 10,
              render: true,
              attrName: 'shortcodeId.innerContent',
              label: 'Select Module',
              description: 'Select a saved Google Drive module.',
              features: {
                sticky: false,
                dynamicContent: false
              },
              component: {
                name: 'divi/select',
                type: 'field',
                props: {
                  options: {
                    '': {
                      label: 'Select Module'
                    }
                  }
                }
              }
            }
          }
        }
      },
      showPreview: {
        type: 'object',
        selector: '{{selector}} .igd-divi-5-preview-toggle',
        default: {
          innerContent: {
            desktop: {
              value: 'on'
            }
          }
        },
        settings: {
          innerContent: {
            groupType: 'group-item',
            item: {
              groupSlug: 'mainContent',
              priority: 20,
              render: true,
              attrName: 'showPreview.innerContent',
              label: 'Show Preview',
              description: 'Show or hide the Google Drive module preview in the builder.',
              features: {
                sticky: false,
                dynamicContent: false
              },
              component: {
                name: 'divi/toggle',
                type: 'field'
              }
            }
          }
        }
      }
    },
    settings: {
      groups: {
        mainContent: {
          panel: 'content',
          priority: 10,
          groupName: 'mainContent',
          component: {
            name: 'divi/composite',
            props: {
              groupLabel: 'Module Configuration'
            }
          }
        }
      },
      content: 'auto',
      design: 'auto',
      advanced: 'auto'
    }
  };

  function getAttrValue(attrs, key, fallback) {
    var attr = attrs && attrs[key];

    if (!attr) {
      return fallback || '';
    }

    if (typeof attr === 'string' || typeof attr === 'number') {
      return attr;
    }

    return attr.innerContent &&
      attr.innerContent.desktop &&
      typeof attr.innerContent.desktop.value !== 'undefined'
      ? attr.innerContent.desktop.value
      : fallback || '';
  }

  function createAttrValue(value) {
    return {
      innerContent: {
        desktop: {
          value: value
        }
      }
    };
  }

  function isPreviewEnabled(value) {
    return value === true || value === 'on' || value === 'true' || value === '1';
  }

  function getPreviewPostId() {
    var parentWindow = window.parent && window.parent !== window ? window.parent : null;
    var windows = parentWindow ? [window, parentWindow] : [window];

    for (var i = 0; i < windows.length; i++) {
      try {
        var win = windows[i];
        var params = new URLSearchParams(win.location.search);
        var keys = ['post', 'post_id', 'p', 'page_id'];

        for (var j = 0; j < keys.length; j++) {
          var postId = parseInt(params.get(keys[j]) || '', 10);

          if (postId) {
            return postId;
          }
        }

        var postIdClass = win.document.body && win.document.body.className && win.document.body.className.match(/(?:^|\s)postid-(\d+)(?:\s|$)/);

        if (postIdClass) {
          return parseInt(postIdClass[1], 10);
        }
      } catch (e) {}
    }

    return 0;
  }

  function getDiviData() {
    var parentWindow = window.parent && window.parent !== window ? window.parent : window;

    return (window.divi && window.divi.data) || (parentWindow.divi && parentWindow.divi.data);
  }

  function updateModuleAttrs(props, attrs) {
    var nextAttrs = Object.assign({}, props.attrs || {}, attrs);
    var saved = false;

    if (props.setAttrs) {
      props.setAttrs(nextAttrs);
      saved = true;
    }

    if (props.setAttributes) {
      props.setAttributes(nextAttrs);
      saved = true;
    }

    if (props.updateAttrs) {
      props.updateAttrs(nextAttrs);
      saved = true;
    }

    if (props.actions && props.actions.updateAttrs) {
      props.actions.updateAttrs(props.id, nextAttrs);
      saved = true;
    }

    if (props.actions && props.actions.updateModuleAttrs) {
      props.actions.updateModuleAttrs(props.id, nextAttrs);
      saved = true;
    }

    if (props.dispatch && props.dispatch.updateAttrs) {
      props.dispatch.updateAttrs(props.id, nextAttrs);
      saved = true;
    }

    if (props.dispatch && props.dispatch.updateModuleAttrs) {
      props.dispatch.updateModuleAttrs(props.id, nextAttrs);
      saved = true;
    }

    if (props.module && props.module.setAttrs) {
      props.module.setAttrs(nextAttrs);
      saved = true;
    }

    if (props.onAttrsChange) {
      props.onAttrsChange(nextAttrs);
      saved = true;
    }

    if (props.onChange) {
      props.onChange(nextAttrs);
      saved = true;
    }

    var diviData = getDiviData();
    var editPostDispatch = diviData && diviData.dispatch && diviData.dispatch('divi/edit-post');

    if (editPostDispatch && editPostDispatch.editModuleAttributes) {
      var items = Object.keys(attrs)
        .filter(function (attrName) {
          return attrs[attrName] && attrs[attrName].innerContent;
        })
        .map(function (attrName) {
          return {
            id: props.id,
            attrName: attrName + '.innerContent',
            value: attrs[attrName].innerContent,
            caller: 'user',
            subName: false
          };
        });

      if (items.length) {
        editPostDispatch.editModuleAttributes({
          items: items,
          historyLabel: wp.i18n.__('Edited Google Drive Module', 'integrate-google-drive'),
          caller: 'user'
        });
        saved = true;
      }
    } else if (editPostDispatch && editPostDispatch.editModuleAttribute) {
      Object.keys(attrs).forEach(function (attrName) {
        if (!attrs[attrName] || !attrs[attrName].innerContent) {
          return;
        }

        editPostDispatch.editModuleAttribute({
          id: props.id,
          attrName: attrName + '.innerContent',
          value: attrs[attrName].innerContent,
          caller: 'user',
          subName: false
        });
        saved = true;
      });
    }

    return saved;
  }

  function getEditorWindow() {
    var parentWindow = window.parent && window.parent !== window ? window.parent : window;

    if (parentWindow.ModuleBuilder && parentWindow.Swal) {
      return parentWindow;
    }

    return window;
  }

  function openModuleBuilder(props, setShortcodes, setLocalAttrs) {
    var editorWindow = getEditorWindow();
    var Swal = editorWindow.Swal;
    var ReactDOM = editorWindow.ReactDOM;
    var ModuleBuilder = editorWindow.ModuleBuilder;
    var documentRef = editorWindow.document;
    var currentId = getAttrValue(props.attrs, 'shortcodeId', '');
    var reactRoot = null;

    if (!Swal || !ReactDOM || !ModuleBuilder || !documentRef) {
      return;
    }

    Swal.fire({
      html: '<div id="igd-divi-5-module-builder" class="igd-module-builder-modal-wrap"></div>',
      showConfirmButton: false,
      allowOutsideClick: false,
      customClass: {
        container: 'igd-swal igd-module-builder-modal-container'
      },
      didOpen: function () {
        var container = documentRef.getElementById('igd-divi-5-module-builder');
        var element = React.createElement(ModuleBuilder, {
          isModuleBuilder: 'divi',
          editId: currentId,
          onUpdate: function (newId, shortcodeData) {
            if (shortcodeData) {
              setShortcodes(function (items) {
                var exists = items.some(function (item) {
                  return String(item.id) === String(newId);
                });

                return exists ? items : items.concat(shortcodeData);
              });
            }

            setSelectedShortcode(props, newId, setLocalAttrs, 'on');

            Swal.close();
          },
          onClose: function () {
            Swal.close();
          }
        });

        if (ReactDOM.createRoot) {
          reactRoot = ReactDOM.createRoot(container);
          reactRoot.render(element);
        } else {
          ReactDOM.render(element, container);
          reactRoot = {
            unmount: function () {
              ReactDOM.unmountComponentAtNode(container);
            }
          };
        }
      },
      willClose: function () {
        if (reactRoot) {
          reactRoot.unmount();
          reactRoot = null;
        }
      }
    });
  }

  function renderModuleSelect(shortcodes, shortcodeId, onChange) {
    return React.createElement(
      'select',
      {
        className: 'igd-divi-5-select',
        value: shortcodeId || '',
        onChange: function (event) {
          onChange(event.target.value);
        }
      },
      [
        React.createElement(
          'option',
          { value: '', key: 'placeholder' },
          wp.i18n.__('Search & select a shortcode', 'integrate-google-drive')
        )
      ].concat(shortcodes.map(function (item) {
        return React.createElement(
          'option',
          { value: item.id, key: item.id },
          '#' + item.id + ' - ' + item.title
        );
      }))
    );
  }

  function setSelectedShortcode(props, id, setLocalAttrs, showPreviewValue) {
    var nextAttrs = {
      shortcodeId: createAttrValue(String(id || '')),
      showPreview: createAttrValue(showPreviewValue || (id ? 'on' : 'off'))
    };

    if (setLocalAttrs) {
      setLocalAttrs(function (currentAttrs) {
        return Object.assign({}, currentAttrs || {}, nextAttrs);
      });
    }

    updateModuleAttrs(props, nextAttrs);
  }

  function getShortcodeOptions() {
    var igd = window.igd || (window.parent && window.parent.igd) || {};
    var options = {
      '': {
        label: wp.i18n.__('Select Module', 'integrate-google-drive')
      }
    };

    (igd.shortcodes || []).forEach(function (item) {
      if (!item || !item.id) {
        return;
      }

      options[String(item.id)] = {
        label: '#' + item.id + ' - ' + (item.title || wp.i18n.__('Untitled Module', 'integrate-google-drive'))
      };
    });

    return options;
  }

  function GoogleDriveModulesEdit(props) {
    var stateAttrs = React.useState({});
    var localAttrs = stateAttrs[0];
    var setLocalAttrs = stateAttrs[1];
    var propHasShortcodeId = Boolean(props.attrs && props.attrs.shortcodeId);
    var propShortcodeId = getAttrValue(props.attrs, 'shortcodeId', '');
    var localShortcodeId = getAttrValue(localAttrs, 'shortcodeId', '');
    var attrs = Object.assign({}, props.attrs || {}, localAttrs || {});
    var shortcodeId = getAttrValue(attrs, 'shortcodeId', '');
    var showPreview = getAttrValue(attrs, 'showPreview', 'on');
    var wp = window.wp || {};
    var igd = window.igd || (window.parent && window.parent.igd) || {};
    var ajax = wp.ajax || (window.parent && window.parent.wp && window.parent.wp.ajax);
    var useEffect = React.useEffect;
    var useState = React.useState;
    var state = useState(igd.shortcodes || []);
    var shortcodes = state[0];
    var setShortcodes = state[1];
    var previewState = useState('');
    var previewContent = previewState[0];
    var setPreviewContent = previewState[1];
    var loadingState = useState(false);
    var isPreviewLoading = loadingState[0];
    var setPreviewLoading = loadingState[1];
    var children = [];

    useEffect(function () {
      if (!localShortcodeId || !propHasShortcodeId) {
        return;
      }

      setLocalAttrs({});
    }, [localShortcodeId, propHasShortcodeId]);

    useEffect(function () {
      if (!ajax || !igd.nonce) {
        return;
      }

      ajax.post('igd_get_shortcodes', {
        per_page: 999,
        status: 'on',
        nonce: igd.nonce
      }).done(function (response) {
        setShortcodes(response.shortcodes || []);
      });
    }, []);

    useEffect(function () {
      if (!ajax || !igd.nonce || !shortcodeId || !isPreviewEnabled(showPreview)) {
        setPreviewContent('');
        return;
      }

      setPreviewLoading(true);

      ajax.post('igd_get_shortcode_content', {
        id: shortcodeId,
        nonce: igd.nonce,
        post_id: getPreviewPostId()
      }).done(function (content) {
        setPreviewContent(content || '');
      }).always(function () {
        setPreviewLoading(false);

        setTimeout(function () {
          var initShortcode = window.initShortcode || (window.parent && window.parent.initShortcode);

          if (initShortcode) {
            initShortcode();
          }
        }, 100);
      });
    }, [shortcodeId, showPreview]);

    if (props.elements && props.elements.styleComponents) {
      children.push(props.elements.styleComponents({ attrName: 'module' }));
    }

    if (!shortcodeId || !isPreviewEnabled(showPreview)) {
      children.push(
        React.createElement(
          'div',
          { className: 'igd-module-placeholder', key: 'placeholder' },
          React.createElement(
            'div',
            { className: 'module-icon icon-shortcodes' },
            React.createElement('img', {
              src: (igd.pluginUrl || '') + '/assets/images/shortcode-builder/types/shortcodes.svg',
              alt: 'Module Icon'
            })
          ),
          React.createElement('h2', { className: 'title' }, wp.i18n.__('Google Drive Modules', 'integrate-google-drive')),
          !shortcodeId && React.createElement('h3', { className: 'subtitle' }, wp.i18n.__('Insert Existing Module', 'integrate-google-drive')),
          !shortcodeId && React.createElement(
            'p',
            { className: 'description' },
            wp.i18n.__('Choose a saved module to insert.', 'integrate-google-drive')
          ),
          !shortcodeId && renderModuleSelect(shortcodes, shortcodeId, function (id) {
            setSelectedShortcode(props, id, setLocalAttrs);
          }),
          !shortcodeId && React.createElement('div', { className: 'divider' }, wp.i18n.__('OR', 'integrate-google-drive')),
          !shortcodeId && React.createElement('h3', { className: 'subtitle' }, wp.i18n.__('Create New Module', 'integrate-google-drive')),
          React.createElement(
            'p',
            { className: 'description' },
            shortcodeId
              ? '[integrate_google_drive id="' + shortcodeId + '"]'
              : wp.i18n.__('Build a new Google Drive module from scratch.', 'integrate-google-drive')
          ),
          React.createElement(
            'button',
            {
              type: 'button',
              className: 'igd-divi-5-button',
              onClick: function () {
                openModuleBuilder(props, setShortcodes, setLocalAttrs);
              }
            },
            shortcodeId ? wp.i18n.__('Configure Module', 'integrate-google-drive') : '+ ' + wp.i18n.__('Add New Module', 'integrate-google-drive')
          ),
          shortcodeId && React.createElement(
            'button',
            {
              type: 'button',
              className: 'igd-divi-5-button is-secondary',
              onClick: function () {
                updateModuleAttrs(props, {
                  showPreview: createAttrValue('on')
                });
                setLocalAttrs(function (currentAttrs) {
                  return Object.assign({}, currentAttrs || {}, {
                    showPreview: createAttrValue('on')
                  });
                });
              }
            },
            wp.i18n.__('Show Preview', 'integrate-google-drive')
          )
        )
      );
    } else if (isPreviewLoading) {
      children.push(
        React.createElement(
          'div',
          { className: 'igd-divi-5-preview-placeholder', key: 'loading' },
          wp.i18n.__('Loading module preview...', 'integrate-google-drive')
        )
      );
    } else if (previewContent && isPreviewEnabled(showPreview)) {
      children.push(
        React.createElement(
          'div',
          {
            className: 'igd-divi-5-preview',
            key: 'preview',
            dangerouslySetInnerHTML: { __html: previewContent }
          }
        )
      );
    } else {
      children.push(
        React.createElement(
          'div',
          { className: 'igd-divi-5-preview-placeholder', key: 'loading' },
          wp.i18n.__('Loading module preview...', 'integrate-google-drive')
        )
      );
    }

    if (ModuleContainer) {
      return React.createElement(
        ModuleContainer,
        {
          attrs: attrs,
          elements: props.elements,
          id: props.id,
          name: props.name
        },
        children
      );
    }

    return React.createElement('div', { className: 'igd-divi-5-google-drive-modules' }, children);
  }

  hooks.addAction('divi.moduleLibrary.registerModuleLibraryStore.after', 'igdGoogleDriveModules', function () {
    metadata.attributes.shortcodeId.settings.innerContent.item.component.props.options = getShortcodeOptions();

    moduleLibrary.registerModule(metadata, {
      renderers: {
        edit: GoogleDriveModulesEdit
      },
      placeholderContent: {}
    });
  });
})();
