// Mermaid 图表点击放大功能
(function() {
  'use strict';

  console.log('Mermaid zoom script loading...');

  // 创建模态框
  function createModal() {
    const modal = document.createElement('div');
    modal.id = 'mermaid-modal';
    modal.innerHTML = `
      <div class="mermaid-modal-overlay">
        <div class="mermaid-modal-content">
          <button class="mermaid-modal-close">&times;</button>
          <div class="mermaid-modal-body"></div>
        </div>
      </div>
    `;
    document.body.appendChild(modal);

    const overlay = modal.querySelector('.mermaid-modal-overlay');
    const content = modal.querySelector('.mermaid-modal-body');
    const closeBtn = modal.querySelector('.mermaid-modal-close');

    // 关闭模态框
    function closeModal() {
      overlay.classList.remove('active');
    }

    closeBtn.addEventListener('click', closeModal);
    overlay.addEventListener('click', function(e) {
      if (e.target === overlay) closeModal();
    });
    document.addEventListener('keydown', function(e) {
      if (e.key === 'Escape') closeModal();
    });

    return { overlay, content };
  }

  const { overlay, content } = createModal();

  // 为 mermaid 图表添加点击事件
  function addClickToMermaid() {
    const mermaids = document.querySelectorAll('.mermaid');
    console.log('Found mermaid elements:', mermaids.length);

    mermaids.forEach(function(el) {
      // 跳过已经处理过的元素
      if (el.dataset.mermaidZoom === 'true') return;
      el.dataset.mermaidZoom = 'true';

      el.style.cursor = 'pointer';
      el.title = '点击查看大图';

      el.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        console.log('Mermaid clicked!');

        // 克隆 mermaid 内容
        const clone = el.cloneNode(true);
        clone.style.cursor = 'default';
        clone.style.title = '';
        // 移除 hover 效果
        clone.style.transform = '';
        clone.style.boxShadow = '';

        content.innerHTML = '';
        content.appendChild(clone);

        overlay.classList.add('active');
        console.log('Modal opened');
      });
    });
  }

  // 多种方式确保能检测到 Mermaid 渲染
  // 1. 立即执行
  addClickToMermaid();

  // 2. 延迟执行
  setTimeout(addClickToMermaid, 500);
  setTimeout(addClickToMermaid, 1000);
  setTimeout(addClickToMermaid, 2000);

  // 3. 监听 DOM 变化
  const observer = new MutationObserver(function(mutations) {
    let shouldUpdate = false;
    mutations.forEach(function(mutation) {
      mutation.addedNodes.forEach(function(node) {
        if (node.nodeType === 1) {
          if (node.classList && node.classList.contains('mermaid')) {
            shouldUpdate = true;
          }
          if (node.querySelectorAll) {
            const mermaids = node.querySelectorAll('.mermaid');
            if (mermaids.length > 0) {
              shouldUpdate = true;
            }
          }
        }
      });
    });

    if (shouldUpdate) {
      setTimeout(addClickToMermaid, 100);
    }
  });

  observer.observe(document.body, {
    childList: true,
    subtree: true
  });

  // 4. 监听路由变化
  const originalPushState = history.pushState;
  const originalReplaceState = history.replaceState;

  history.pushState = function() {
    originalPushState.apply(this, arguments);
    setTimeout(addClickToMermaid, 500);
  };

  history.replaceState = function() {
    originalReplaceState.apply(this, arguments);
    setTimeout(addClickToMermaid, 500);
  };

  window.addEventListener('popstate', function() {
    setTimeout(addClickToMermaid, 500);
  });

  // 5. 使用定期检查（前 10 秒）
  let checkCount = 0;
  const checkInterval = setInterval(function() {
    addClickToMermaid();
    checkCount++;
    if (checkCount >= 20) {
      clearInterval(checkInterval);
    }
  }, 500);

  console.log('Mermaid zoom 功能已加载');
})();
