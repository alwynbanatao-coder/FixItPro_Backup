-- Preserve existing review reports while adding explicit administrative outcomes.
ALTER TABLE `review_reports`
  MODIFY COLUMN `status` ENUM('pending','upheld','not_upheld','resolved','dismissed','removed')
  NOT NULL DEFAULT 'pending';
