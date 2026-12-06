</div> </div> </div> <div class="sidebar-overlay"></div>

    <script>
    document.addEventListener("DOMContentLoaded", function() {
        const sidebarMenu = document.querySelector('.sidebar-menu');

        if (sidebarMenu) {
            // 1. RESTAURAR POSIÇÃO: Verifica se tem uma posição salva e aplica
            const savedPosition = sessionStorage.getItem('sidebarScrollPos');
            
            if (savedPosition) {
                sidebarMenu.scrollLeft = savedPosition;
            } else {
                // Opcional: Se não tiver nada salvo, centraliza o item ativo (o botão verde)
                const activeLink = sidebarMenu.querySelector('a.active');
                if (activeLink) {
                    activeLink.scrollIntoView({ inline: 'center', behavior: 'auto' });
                }
            }

            // 2. SALVAR POSIÇÃO: Antes de sair da página (clicar em link ou atualizar)
            window.addEventListener('beforeunload', function() {
                sessionStorage.setItem('sidebarScrollPos', sidebarMenu.scrollLeft);
            });
        }
    });
    </script>

    <!-- PWA: Registro do Service Worker e Banner de Instalação (Android / iOS) -->
    <div id="pwaInstallBanner" style="display:none; position:fixed; bottom:74px; left:12px; right:12px; max-width:420px; margin:0 auto; background:#ffffff; border:1px solid #e9d5ff; border-left:4px solid #8e44ad; border-radius:12px; padding:12px 14px; box-shadow:0 8px 24px rgba(15,23,42,0.14); z-index:9998; align-items:center; justify-content:space-between; gap:10px;">
        <div style="font-size:0.84rem; color:#1e293b; line-height:1.35;">
            <strong style="display:block; color:#7e22ce;"><i class="fas fa-mobile-alt"></i> Instalar App do Professor</strong>
            <span id="pwaInstallText">Tenha acesso rápido direto da tela inicial.</span>
        </div>
        <div style="display:flex; align-items:center; gap:6px; flex-shrink:0;">
            <button type="button" id="pwaInstallBtn" style="display:none; background:#8e44ad; color:#fff; border:none; padding:7px 12px; border-radius:8px; font-size:0.8rem; font-weight:600; cursor:pointer;">Instalar</button>
            <button type="button" onclick="dismissPwaBanner()" style="background:#f1f5f9; color:#475569; border:none; width:28px; height:28px; border-radius:8px; font-weight:700; cursor:pointer;" title="Fechar">&times;</button>
        </div>
    </div>
    <script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('./sw.js').catch(() => {});
        });
    }
    let deferredPwaPrompt = null;
    function dismissPwaBanner() {
        const b = document.getElementById('pwaInstallBanner');
        if (b) b.style.display = 'none';
        localStorage.setItem('sge_pwa_teacher_dismissed_at', String(Date.now()));
    }
    function shouldShowPwaBanner(key) {
        if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true) return false;
        const ts = parseInt(localStorage.getItem(key) || '0', 10);
        return !ts || (Date.now() - ts) > (6 * 60 * 60 * 1000);
    }
    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        deferredPwaPrompt = e;
        if (!shouldShowPwaBanner('sge_pwa_teacher_dismissed_at')) return;
        const b = document.getElementById('pwaInstallBanner');
        const btn = document.getElementById('pwaInstallBtn');
        if (b && btn) {
            b.style.display = 'flex';
            btn.style.display = 'inline-block';
            btn.onclick = async () => {
                deferredPwaPrompt.prompt();
                await deferredPwaPrompt.userChoice;
                deferredPwaPrompt = null;
                b.style.display = 'none';
            };
        }
    });
    document.addEventListener('DOMContentLoaded', () => {
        const isIos = /iphone|ipad|ipod/i.test(navigator.userAgent);
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
        if (isIos && !isStandalone && localStorage.getItem('sge_pwa_teacher_dismissed') !== '1') {
            const b = document.getElementById('pwaInstallBanner');
            const txt = document.getElementById('pwaInstallText');
            if (b && txt) {
                txt.innerHTML = 'No iPhone: toque em <strong>Compartilhar</strong> <i class="fas fa-share-square"></i> e <strong>Adicionar à Tela de Início</strong>.';
                b.style.display = 'flex';
            }
        }
    });
    </script>
    <!-- Modal Padrão SGE (Professor) -->
    <div id="sgeSysModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:10000; align-items:center; justify-content:center; padding:16px;">
        <div style="background:#fff; border-radius:14px; max-width:400px; width:100%; padding:24px; text-align:center; box-shadow:0 15px 35px rgba(15,23,42,0.2);">
            <div id="sgeSysModalIcon" style="width:54px; height:54px; border-radius:50%; margin:0 auto 14px auto; display:flex; align-items:center; justify-content:center; font-size:1.5rem; background:#f3e8ff; color:#8e44ad;">
                <i class="fas fa-info-circle"></i>
            </div>
            <h3 id="sgeSysModalTitle" style="margin:0 0 8px 0; font-size:1.15rem; color:#0f172a;">Aviso</h3>
            <p id="sgeSysModalMsg" style="margin:0 0 20px 0; font-size:0.9rem; color:#475569; line-height:1.5;"></p>
            <div id="sgeSysModalActions" style="display:flex; gap:10px; justify-content:center;"></div>
        </div>
    </div>
    <script>
    function sgeCloseModal() {
        const m = document.getElementById('sgeSysModal');
        if (m) m.style.display = 'none';
    }
    function sgeAlertModal(title, msg, type = 'info') {
        const m = document.getElementById('sgeSysModal');
        const ic = document.getElementById('sgeSysModalIcon');
        const ti = document.getElementById('sgeSysModalTitle');
        const ms = document.getElementById('sgeSysModalMsg');
        const ac = document.getElementById('sgeSysModalActions');
        const isErr = (type === 'error');
        const isOk = (type === 'success');
        ic.style.background = isErr ? '#fee2e2' : (isOk ? '#dcfce7' : '#f3e8ff');
        ic.style.color = isErr ? '#dc2626' : (isOk ? '#16a34a' : '#8e44ad');
        ic.innerHTML = isErr ? '<i class="fas fa-exclamation-triangle"></i>' : (isOk ? '<i class="fas fa-check-circle"></i>' : '<i class="fas fa-info-circle"></i>');
        ti.textContent = title || 'Aviso';
        ms.textContent = msg || '';
        ac.innerHTML = '<button type="button" onclick="sgeCloseModal()" style="flex:1; padding:10px 16px; border:none; border-radius:8px; background:#8e44ad; color:#fff; font-weight:600; cursor:pointer;">OK</button>';
        m.style.display = 'flex';
    }
    function sgeConfirmModal(title, msg, onConfirm, isDanger = true) {
        const m = document.getElementById('sgeSysModal');
        const ic = document.getElementById('sgeSysModalIcon');
        const ti = document.getElementById('sgeSysModalTitle');
        const ms = document.getElementById('sgeSysModalMsg');
        const ac = document.getElementById('sgeSysModalActions');
        ic.style.background = isDanger ? '#fee2e2' : '#f3e8ff';
        ic.style.color = isDanger ? '#dc2626' : '#8e44ad';
        ic.innerHTML = isDanger ? '<i class="fas fa-trash-alt"></i>' : '<i class="fas fa-question-circle"></i>';
        ti.textContent = title || 'Confirmar';
        ms.textContent = msg || '';
        ac.innerHTML = '';
        const btnCancel = document.createElement('button');
        btnCancel.type = 'button';
        btnCancel.textContent = 'Cancelar';
        btnCancel.style.cssText = 'flex:1; padding:10px 16px; border:none; border-radius:8px; background:#e2e8f0; color:#334155; font-weight:600; cursor:pointer;';
        btnCancel.onclick = sgeCloseModal;
        const btnOk = document.createElement('button');
        btnOk.type = 'button';
        btnOk.textContent = 'Confirmar';
        btnOk.style.cssText = 'flex:1; padding:10px 16px; border:none; border-radius:8px; background:' + (isDanger ? '#dc2626' : '#8e44ad') + '; color:#fff; font-weight:600; cursor:pointer;';
        btnOk.onclick = () => { sgeCloseModal(); if (typeof onConfirm === 'function') onConfirm(); };
        ac.appendChild(btnCancel);
        ac.appendChild(btnOk);
        m.style.display = 'flex';
    }
    </script>
</body>
</html>