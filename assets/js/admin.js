(() => {
  const config = window.mowjWoo;

  if (!config) {
    return;
  }

  const notice = document.getElementById('mowj-woo-notice');
  const fieldValue = (id) => document.getElementById(id)?.value.trim() ?? '';

  const showNotice = (type, message) => {
    if (!notice) {
      return;
    }

    notice.className = `notice notice-${type}`;
    notice.textContent = message;
    notice.hidden = false;
  };

  const post = async (action, fields = {}) => {
    const body = new URLSearchParams({ action, nonce: config.nonce });

    Object.entries(fields).forEach(([key, value]) => body.append(key, value));

    const response = await fetch(config.ajaxUrl, {
      method: 'POST',
      credentials: 'same-origin',
      body,
    });

    let payload = null;

    try {
      payload = await response.json();
    } catch {
      payload = null;
    }

    if (!payload || payload.success !== true) {
      throw new Error(payload?.data?.message || config.i18n.failed);
    }

    return payload.data || {};
  };

  const bind = (id, handler) => {
    const button = document.getElementById(id);

    if (!button) {
      return;
    }

    button.addEventListener('click', async () => {
      const label = button.textContent;
      button.disabled = true;
      button.textContent = config.i18n.working;

      try {
        await handler();
      } catch (error) {
        showNotice('error', error.message || config.i18n.failed);
      } finally {
        button.disabled = false;
        button.textContent = label;
      }
    });
  };

  bind('mowj-woo-send-otp', async () => {
    const data = await post('mowj_woo_send_otp', {
      base_url: fieldValue('mowj-woo-base-url'),
      mobile: fieldValue('mowj-woo-mobile'),
    });

    if (data.step !== 'verify') {
      window.location.reload();
      return;
    }

    document.getElementById('mowj-woo-verify-mobile').value = data.mobile || '';
    document.getElementById('mowj-woo-verify-hint').textContent = config.i18n.codeSent.replace('%s', data.mobile || '');
    document.getElementById('mowj-woo-verify-step').hidden = false;
    showNotice('success', config.i18n.codeSent.replace('%s', data.mobile || ''));
  });

  bind('mowj-woo-verify-otp', async () => {
    await post('mowj_woo_verify_otp', {
      mobile: fieldValue('mowj-woo-verify-mobile'),
      code: fieldValue('mowj-woo-code'),
    });

    window.location.reload();
  });

  bind('mowj-woo-select-shop', async () => {
    await post('mowj_woo_select_shop', { shop_id: fieldValue('mowj-woo-shop') });

    window.location.reload();
  });

  bind('mowj-woo-test', async () => {
    const data = await post('mowj_woo_test_connection');

    showNotice('success', data.message || '');
  });

  bind('mowj-woo-disconnect', async () => {
    await post('mowj_woo_disconnect');

    window.location.reload();
  });
})();
