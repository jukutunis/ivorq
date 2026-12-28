import React from 'react';
import Icon from '../primitives/Icon';

// There is no authorized global search endpoint yet. Do not render a fake
// input or shortcut that appears to search operational guest data.
export default function GlobalSearch() {
  return (
    <div className="global-search-container global-search-unavailable" aria-label="Global search unavailable">
      <span aria-hidden="true"><Icon name="search" className="global-search-icon" /></span>
      <span className="global-search-input">Global search unavailable</span>
    </div>
  );
}
