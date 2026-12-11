(() => {
  'use strict';

  const descriptors = {
    1: 'Terrible',
    2: 'Poor',
    3: 'Okay',
    4: 'Good',
    5: 'Excellent',
  };

  function initializeReviewPanels() {
    document.querySelectorAll('[data-specific-review-form]').forEach(form => {
      if (form.dataset.reviewPanelReady === 'true') return;
      form.dataset.reviewPanelReady = 'true';

      const ratingInput = form.querySelector('[data-rating-value]');
      const starGroup = form.querySelector('[role="radiogroup"]');
      const stars = Array.from(form.querySelectorAll('[data-rating-option]'));
      const descriptor = form.querySelector('[data-rating-descriptor]');
      const ratingError = form.querySelector('[data-rating-error]');
      const feedback = form.querySelector('textarea[name="comment"]');
      const feedbackCount = form.querySelector('[data-feedback-count]');
      let selectedRating = Number(ratingInput.value) || 0;
      let hoveredRating = 0;

      const renderStars = () => {
        const displayedRating = hoveredRating || selectedRating;
        stars.forEach(star => {
          const value = Number(star.dataset.ratingOption);
          star.classList.toggle('is-highlighted', value <= displayedRating);
          star.setAttribute('aria-checked', String(value === selectedRating));
          star.tabIndex = value === (selectedRating || 1) ? 0 : -1;
        });
        descriptor.textContent = displayedRating
          ? `${displayedRating.toFixed(1)} — ${descriptors[displayedRating]}`
          : 'Choose a rating';
      };

      const chooseRating = (rating, focus = false) => {
        selectedRating = rating;
        ratingInput.value = String(rating);
        ratingError.hidden = true;
        starGroup.removeAttribute('aria-invalid');
        renderStars();
        if (focus) stars[rating - 1].focus();
      };

      stars.forEach((star, index) => {
        const rating = Number(star.dataset.ratingOption);
        star.addEventListener('pointerenter', () => {
          hoveredRating = rating;
          renderStars();
        });
        star.addEventListener('focus', () => {
          hoveredRating = 0;
          renderStars();
        });
        star.addEventListener('click', () => chooseRating(rating));
        star.addEventListener('keydown', event => {
          let nextRating = rating;
          if (event.key === 'ArrowRight' || event.key === 'ArrowUp') nextRating = rating === 5 ? 1 : rating + 1;
          else if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') nextRating = rating === 1 ? 5 : rating - 1;
          else if (event.key === 'Home') nextRating = 1;
          else if (event.key === 'End') nextRating = 5;
          else return;
          event.preventDefault();
          chooseRating(nextRating, true);
        });
        star.addEventListener('pointerleave', () => {
          hoveredRating = 0;
          renderStars();
        });
        if (index === 0) star.setAttribute('aria-describedby', `${starGroup.id}-help`);
      });

      feedback.addEventListener('input', () => {
        feedbackCount.textContent = `${Array.from(feedback.value).length.toLocaleString()} / 2,000 characters`;
      });
      feedback.dispatchEvent(new Event('input'));
      renderStars();

      form.addEventListener('submit', event => {
        if (ratingInput.value) return;
        event.preventDefault();
        ratingError.textContent = 'Choose a star rating before submitting your review.';
        ratingError.hidden = false;
        starGroup.setAttribute('aria-invalid', 'true');
        stars[0].focus();
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initializeReviewPanels, { once: true });
  } else {
    initializeReviewPanels();
  }
})();
