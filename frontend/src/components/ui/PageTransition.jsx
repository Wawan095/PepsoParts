import React from 'react';

export default function PageTransition({ routeKey, children, className = '' }) {
  return (
    <div key={routeKey} className={`animate-page-enter ${className}`}>
      {children}
    </div>
  );
}
