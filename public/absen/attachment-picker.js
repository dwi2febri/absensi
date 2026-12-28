(() => {
  let active;
  window.semarPickAttachments = (extensions, multiple, maxBytes) => {
    active?.();
    return new Promise((resolve, reject) => {
      const input = document.createElement('input');
      input.type = 'file';
      input.accept = extensions.split(',').map(extension => '.' + extension).join(',');
      if (extensions === 'pdf') input.accept += ',application/pdf';
      input.multiple = multiple;
      input.style.cssText = 'position:fixed;left:0;top:0;width:1px;height:1px;opacity:0;pointer-events:none';
      let settled = false;
      let reading = false;
      const finish = (files, error) => {
        if (settled) return;
        settled = true;
        input.remove();
        if (active === cancel) active = undefined;
        if (error) reject(error); else resolve(files);
      };
      const cancel = () => finish([]);
      active = cancel;
      input.addEventListener('cancel', () => { if (!reading) cancel(); });
      input.addEventListener('change', async () => {
        if (settled || reading) return;
        reading = true;
        try {
          const selected = Array.from(input.files || []);
          if (selected.length > 5) throw new Error('Maksimal 5 lampiran per pengajuan.');
          const result = [];
          for (const file of selected) {
            const extension = file.name.split('.').pop().toLowerCase();
            if (!extensions.split(',').includes(extension)) throw new Error('Format lampiran tidak sesuai. Pilih berkas yang diizinkan.');
            if (file.size > maxBytes) throw new Error('Ukuran lampiran maksimal ' + maxBytes / 1048576 + ' MB per file.');
            if (!file.size) throw new Error('Berkas kosong. Unduh berkas dari iCloud ke iPhone terlebih dahulu.');
            let timer;
            const buffer = await Promise.race([
              file.arrayBuffer(),
              new Promise((_, fail) => { timer = setTimeout(() => fail(new Error('Berkas belum dapat dibaca. Simpan di File > Di iPhone Saya, lalu pilih ulang.')), 60000); }),
            ]).finally(() => clearTimeout(timer));
            result.push({name: file.name, mime: file.type, bytes: new Uint8Array(buffer)});
          }
          finish(result);
        } catch (error) {
          finish(null, new Error(error?.message || 'Lampiran gagal dibaca. Simpan berkas di iPhone, lalu pilih ulang.'));
        }
      });
      document.body.appendChild(input);
      try { input.click(); } catch (error) { finish(null, error); }
    });
  };
})();
